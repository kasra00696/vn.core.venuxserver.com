<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/operations.php';
require_once __DIR__ . '/schema_migrations.php';

$run = null;
$start = hrtime(true);
try {
    $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, DB_NAME, DB_USER, DB_PASS);
    if (corePendingMigrations($pdo)) throw new RuntimeException('Pending database migration.');
    VenuxModuleManager::init($pdo);
    $key = hash('sha256', 'venux-operations:' . DB_NAME);
    $claim = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $claim->execute([$key]);
    if ((int)$claim->fetchColumn() !== 1) exit;
    try {
        $pdo->prepare("INSERT INTO core_operation_runs(release_id) VALUES (?)")->execute([coreReleaseId()]);
        $run = $pdo->lastInsertId();
        $smsErrors = 0;
        $batch = coreReviewPayments($pdo);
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
            } else {
                $smsErrors++;
                if ((int)$job['attempts'] !== 5) continue;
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

        $pdo->exec('DELETE FROM sso_sms_login WHERE expires_at<=NOW() LIMIT 1000');
        $pdo->exec('DELETE FROM sso_email_login WHERE expires_at<=NOW() LIMIT 1000');
        $pdo->exec("DELETE FROM user_tokens WHERE expires_at<=NOW() LIMIT 1000");
        $pdo->exec("DELETE FROM user_browser_sessions WHERE expires_at<=NOW() LIMIT 1000");
        $pdo->exec("DELETE FROM core_operation_runs WHERE started_at<NOW()-INTERVAL 90 DAY LIMIT 1000");
        $pdo->exec('DELETE FROM core_incidents WHERE created_at<NOW()-INTERVAL 90 DAY LIMIT 1000');
        require_once __DIR__.'/integrations.php';
        sendSsoDeliveries($pdo);
        $pdo->exec('DELETE FROM sso_events WHERE created_at<NOW()-INTERVAL 90 DAY LIMIT 5000');
        $pdo->exec('DELETE FROM sso_deliveries WHERE created_at<NOW()-INTERVAL 30 DAY LIMIT 1000');
        $degraded = $batch['errors'] + $smsErrors > 0;
        $pdo->prepare("UPDATE core_operation_runs SET finished_at=NOW(),outcome=?,attempts=?,settled=?,errors=?,sms_errors=?,duration_ms=? WHERE id=?")
            ->execute([$degraded?'degraded':'ok',$batch['attempts'],$batch['settled'],$batch['errors'],$smsErrors,
                intdiv(hrtime(true)-$start,1000000),$run]);
        $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('core_operations_last_completed', NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        coreIncident($pdo,'operations',$e);
        if ($run) $pdo->prepare("UPDATE core_operation_runs SET finished_at=NOW(), outcome='failed' WHERE id=?")->execute([$run]);
        throw $e;
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
    }
    if ($degraded) {
        fwrite(STDERR,"Core run #$run completed with errors. See Health.\n");
        exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR,'Core worker failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
