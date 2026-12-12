<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (isset($argv[1])) {
    if (!is_file($argv[1]) || !is_readable($argv[1])) {
        fwrite(STDERR, "Cannot read installed database credentials.\n");
        exit(1);
    }
    require_once $argv[1];
}
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/invoice_payment.php';
require_once __DIR__ . '/../includes/schema_migrations.php';

try {
    $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, DB_NAME, DB_USER, DB_PASS);
    if (corePendingMigrations($pdo)) {
        throw new RuntimeException('Pending database migration.');
    }
    VenuxModuleManager::init($pdo);
    $key = hash('sha256', 'venux-operations:' . DB_NAME);
    $claim = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $claim->execute([$key]);
    if ((int)$claim->fetchColumn() !== 1) {
        exit;
    }
    try {
        $candidates = $pdo->query("SELECT i.invoice_num FROM invoices i
            WHERE i.status = 'pending' AND i.authority IS NOT NULL
              AND i.expires_at <= NOW() AND i.expires_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)
              AND NOT EXISTS (SELECT 1 FROM invoice_events e WHERE e.invoice_id = i.id
                AND e.event <> 'issued' AND e.created_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE))
            ORDER BY i.expires_at DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($candidates as $number) {
            try {
                $invoice = findInvoice($pdo, $number);
                if ($invoice) {
                    verifyInvoicePayment($pdo, $invoice);
                }
            } catch (Throwable $e) {
                error_log('Background invoice verification failed for ' . $number);
            }
        }

        $jobs = $pdo->query("SELECT j.invoice_id, j.provider_local_id, j.attempts, i.invoice_num, i.amount_irr, i.payment_ref_id, i.user_id
            FROM invoice_notification_jobs j JOIN invoices i ON i.id = j.invoice_id
            WHERE j.completed_at IS NULL AND j.attempts < 6 AND j.next_attempt_at <= NOW()
            ORDER BY j.next_attempt_at LIMIT 10")->fetchAll();
        foreach ($jobs as $job) {
            if (!VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
                break;
            }
            $pdo->prepare('UPDATE invoice_notification_jobs
                SET attempts = attempts + 1, next_attempt_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE invoice_id = ?')
                ->execute([$job['invoice_id']]);
            $results = VenuxModuleManager::triggerHook('on_payment_success', $job + ['ref_id' => $job['payment_ref_id']]);
            if (array_key_exists('sms_kavenegar', $results)
                && (!isset($results['sms_kavenegar']['result']) || !empty($results['sms_kavenegar']['result']['success']))) {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('UPDATE invoice_notification_jobs SET completed_at = NOW() WHERE invoice_id = ?')
                        ->execute([$job['invoice_id']]);
                    recordInvoiceEvent($pdo, (int)$job['invoice_id'],
                        !empty($results['sms_kavenegar']['result']['success']) ? 'receipt_sms_accepted' : 'receipt_sms_skipped');
                    $pdo->commit();
                } finally {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            } elseif ((int)$job['attempts'] === 5) {
                recordInvoiceEvent($pdo, (int)$job['invoice_id'], 'receipt_sms_failed');
            }
        }
        if (VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
            require_once __DIR__ . '/../includes/kavenegar.php';
            refreshKavenegarDelivery($pdo);
        }
        $pdo->exec('DELETE FROM core_auth_limits WHERE started_at < DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 10000');
        $pdo->exec('DELETE FROM core_recovery_challenges WHERE expires_at <= NOW() LIMIT 10000');
        $pdo->exec('DELETE FROM control_sms_requests WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY) LIMIT 10000');
        $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('core_operations_last_completed', NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Core operations failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
