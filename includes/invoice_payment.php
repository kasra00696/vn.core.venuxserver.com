<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__ . '/client_auth.php';
require_once __DIR__ . '/zarinpal.php';
require_once __DIR__ . '/../core/ModuleManager.php';

const CORE_WALLET_CLIENT = 'core_wallet';

function findInvoice(PDO $pdo, string $invoiceNum, string $authority = ''): ?array
{
    $lookup = $invoiceNum !== '' ? 'i.invoice_num' : 'i.authority';
    $stmt = $pdo->prepare("
        SELECT i.*, m.payment_kind, m.merchant_id, m.sandbox,
               (i.expires_at <= NOW()) AS checkout_expired,
               GREATEST(0,TIMESTAMPDIFF(SECOND,NOW(),i.expires_at)) AS remaining_seconds
        FROM invoices i LEFT JOIN invoice_integrations m ON m.invoice_id = i.id
        WHERE {$lookup} = ? LIMIT 1
    ");
    $stmt->execute([$invoiceNum !== '' ? $invoiceNum : $authority]);
    $invoice = $stmt->fetch();
    return $invoice ?: null;
}

function coreInvoiceFilter(string $status): string
{
    return match ($status) {
        'review' => "i.status = 'pending' AND i.authority IS NOT NULL AND (i.expires_at <= NOW() OR EXISTS
            (SELECT 1 FROM invoice_events e WHERE e.invoice_id=i.id AND e.event IN ('gateway_unavailable','gateway_review','not_confirmed')))",
        'expired' => "(i.status='expired' OR (i.status='pending' AND i.expires_at<=NOW() AND i.authority IS NOT NULL))",
        'pending' => "i.status='pending' AND i.expires_at>NOW() AND i.authority IS NOT NULL",
        'failed' => "(i.status='failed' OR (i.status='pending' AND i.authority IS NULL))",
        'paid' => "i.status='paid'",
        'canceled' => "i.status='canceled'",
        default => throw new InvalidArgumentException("Invalid invoice filter"),
    };
}

function invoiceStatus(array $invoice): string
{
    if ($invoice['status'] === 'pending' && array_key_exists('authority', $invoice) && empty($invoice['authority'])) {
        return 'failed';
    }
    if ($invoice['status'] === 'pending' && !empty($invoice['checkout_expired'])) {
        return 'expired';
    }
    return $invoice['status'];
}

function invoiceGatewayUrl(array $invoice, PDO $pdo): string
{
    $sandbox = $invoice['sandbox'] === null
        ? getSystemSetting($pdo, 'zarinpal_sandbox', '0') === '1' : (bool)$invoice['sandbox'];
    $host = $sandbox ? 'sandbox.zarinpal.com' : 'payment.zarinpal.com';
    return "https://{$host}/pg/StartPay/" . rawurlencode($invoice['authority']);
}

function invoiceReturn(array $invoice, string $status): void
{
    if ($invoice['client_id'] === CORE_WALLET_CLIENT) {
        integrationRedirect('/user_wallet.php', ['invoice' => $invoice['invoice_num'], 'result' => $status]);
    }

    $client = integrationClients()[$invoice['client_id']] ?? [];
    if (integrationCallbackAllowed($client, 'payment_callbacks', $invoice['callback_url'])) {
        integrationRedirect($invoice['callback_url'], [
            'status' => $status,
            'invoice_num' => $invoice['invoice_num'],
            'ref_id' => $status === 'success' ? $invoice['payment_ref_id'] : null,
            'order_id' => $invoice['client_order_id'],
            'amount' => $invoice['amount_irr'],
        ]);
    }

    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    echo [
        'success' => 'پرداخت ثبت شد.',
        'expired' => 'مهلت شروع پرداخت به پایان رسیده است.',
        'pending' => 'ثبت پرداخت هنوز تأیید نشده است. همین فاکتور را پیگیری کنید.',
        'failed' => 'پرداخت تأیید نشد.',
    ][$status];
    exit;
}

function recordInvoiceEvent(PDO $pdo, int $id, string $event, ?string $detail = null): void
{
    $pdo->prepare('INSERT INTO invoice_events (invoice_id, event, detail) VALUES (?, ?, ?)')
        ->execute([$id, $event, $detail]);
}

function verifyInvoicePayment(PDO $pdo, array $invoice): ?array
{
    if ($invoice['status'] === 'paid') {
        return $invoice;
    }
    $key = hash('sha256', 'venux-verify:' . $invoice['id']);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$key]);
    if ((int)$lock->fetchColumn() !== 1) {
        return null;
    }
    try {
        $current = findInvoice($pdo, $invoice['invoice_num']);
        if (!$current || empty($current['authority'])) {
            return null;
        }
        return $current['status'] === 'paid' ? $current : settleCoreInvoice($pdo, $current);
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
    }
}

function settleCoreInvoice(PDO $pdo, array $invoice): ?array
{
    $merchant = $invoice['merchant_id'] ?? getSystemSetting($pdo, 'zarinpal_merchant_id', '');
    $sandbox = $invoice['sandbox'] === null
        ? getSystemSetting($pdo, 'zarinpal_sandbox', '0') === '1' : (bool)$invoice['sandbox'];
    $result = verifyZarinPalPayment($merchant, (int)$invoice['amount_irr'], $invoice['authority'], $sandbox);
    if (!$result['success'] || $result['ref_id'] === '') {
        $providerCode = $result['error_code'] ?? $result['code'] ?? null;
        $event = $providerCode === null ? 'gateway_unavailable'
            : ((int)$providerCode === -51 ? 'not_confirmed' : 'gateway_review');
        recordInvoiceEvent($pdo, (int)$invoice['id'], $event, is_numeric($providerCode) ? (string)(int)$providerCode : null);
        return null;
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? FOR UPDATE');
        $stmt->execute([$invoice['id']]);
        $current = $stmt->fetch();
        if (!$current || $current['authority'] !== $invoice['authority']) {
            throw new RuntimeException('Invoice disappeared or its gateway authority changed.');
        }
        if ($current['status'] === 'paid') {
            $pdo->commit();
            return $current;
        }

        $userId = (int)$current['user_id'];
        $alreadyRecorded = false;
        if ($userId > 0) {
            $kind = $invoice['payment_kind'];
            // Legacy invoices retain the classification in effect when issued.
            if ($kind === null) {
                $kind = str_contains($current['client_id'], 'topup')
                    || str_contains($current['client_order_id'] ?? '', 'TOPUP')
                    || str_contains($current['description'], 'شارژ') ? 'wallet_topup' : 'order';
            }
            $delta = $kind === 'wallet_topup' ? (int)$current['amount_irr'] : 0;
            $pdo->prepare('INSERT INTO wallets (user_id, balance_irr) VALUES (?, 0) ON DUPLICATE KEY UPDATE user_id = user_id')
                ->execute([$userId]);
            $wallet = $pdo->prepare('SELECT id, balance_irr FROM wallets WHERE user_id = ? FOR UPDATE');
            $wallet->execute([$userId]);
            $row = $wallet->fetch();
            // Older versions could overwrite the invoice status after committing the ledger.
            $entry = $pdo->prepare('SELECT 1 FROM wallet_transactions WHERE wallet_id = ? AND authority_code = ? LIMIT 1');
            $entry->execute([$row['id'], $current['authority']]);
            $alreadyRecorded = (bool)$entry->fetchColumn();
            if (!$alreadyRecorded) {
                $balance = (int)$row['balance_irr'];
                if ($delta > 0) {
                    if ($delta > PHP_INT_MAX - $balance) {
                        throw new OverflowException('Wallet balance exceeds the supported range.');
                    }
                    $balance += $delta;
                    $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$balance, $row['id']]);
                }

                $pdo->prepare('INSERT INTO wallet_transactions
                    (wallet_id, amount, balance_after, type, service_source, reference_id, authority_code, description)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([
                        $row['id'], $delta, $balance, $delta > 0 ? 'gateway_deposit' : 'service_purchase',
                        $current['client_id'], $result['ref_id'], $current['authority'], $current['description'],
                    ]);
            }
        }

        $pdo->prepare("UPDATE invoices SET status = 'paid', payment_ref_id = ?, card_pan = COALESCE(?, card_pan), paid_at = COALESCE(paid_at, NOW()) WHERE id = ?")
            ->execute([$result['ref_id'], $result['card_pan'], $current['id']]);
        recordInvoiceEvent($pdo, (int)$current['id'], 'settled', (string)$result['ref_id']);
        if (!$alreadyRecorded && $userId > 0) {
            $pdo->prepare('INSERT INTO invoice_notification_jobs (invoice_id, provider_local_id) VALUES (?, ?)')
                ->execute([$current['id'], random_int(1000000000000, 9007199254740991)]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Payment settlement failed for invoice ' . $invoice['invoice_num']);
        throw $e;
    }

    $current['status'] = 'paid';
    $current['payment_ref_id'] = $result['ref_id'];
    error_log('Payment settlement confirmed for invoice ' . $current['invoice_num']);
    if ($alreadyRecorded) {
        return $current;
    }
    if ($userId > 0) {
        logUserActivity($pdo, $userId, 'payment_success', 'success', 'پرداخت فاکتور ' . $current['invoice_num'] . ' ثبت شد.');
    }
    return $current;
}
