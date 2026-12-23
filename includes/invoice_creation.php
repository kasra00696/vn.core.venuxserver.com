<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__ . '/invoice_payment.php';

function issueInvoice(
    PDO $pdo,
    string $clientId,
    ?int $userId,
    int $amount,
    string $description,
    string $callback,
    string $orderId,
    string $key,
    string $kind,
    bool $directCheckout = false
): array {
    $requestKey = hash('sha256', $directCheckout ? "checkout:$clientId:$key" : $clientId . ':' . $key);
    $requestHash = hash('sha256', json_encode(
        [$amount, $description, $callback, $orderId, $kind, $userId],
        JSON_THROW_ON_ERROR
    ));
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$requestKey]);
    if ((int)$lock->fetchColumn() !== 1) {
        return [409, ['success' => false, 'message' => 'درخواست این فاکتور در حال رسیدگی است.']];
    }

    $orderLock = null;
    try {
        $stmt = $pdo->prepare('SELECT i.*, m.request_hash, m.merchant_id, m.sandbox
            FROM invoice_integrations m JOIN invoices i ON i.id = m.invoice_id WHERE m.request_key = ?');
        $stmt->execute([$requestKey]);
        $invoice = $stmt->fetch();
        $reused = (bool)$invoice;
        if ($invoice && !hash_equals($invoice['request_hash'], $requestHash)) {
            return [409, ['success' => false, 'message' => 'این کلید قبلاً با اطلاعات دیگری ثبت شده است.']];
        }

        if (!$invoice && $directCheckout && $kind === 'order') {
            $lockName = hash('sha256', "checkout-order:$clientId:$orderId");
            $lock->execute([$lockName]);
            if ((int)$lock->fetchColumn() !== 1) {
                return [409, ['success' => false, 'message' => 'درخواست این سفارش در حال رسیدگی است.']];
            }
            $orderLock = $lockName;
            $existingOrder = $pdo->prepare("SELECT 1 FROM invoices i LEFT JOIN invoice_integrations m ON m.invoice_id = i.id
                WHERE i.client_id = ? AND i.client_order_id = ? AND BINARY i.client_order_id = BINARY ?
                    AND (m.payment_kind = 'order' OR m.payment_kind IS NULL) LIMIT 1");
            $existingOrder->execute([$clientId, $orderId, $orderId]);
            if ($existingOrder->fetchColumn() !== false) {
                return [409, ['success' => false, 'message' => 'برای این سفارش قبلاً فاکتور صادر شده است.']];
            }
        }

        $base = rtrim(getenv('VENUX_CORE_BASE_URL') ?: 'https://core.venuxserver.com', '/');
        if (!isHttpsCallback($base) || parse_url($base, PHP_URL_QUERY) !== null) {
            return [503, ['success' => false, 'message' => 'نشانی عمومی هسته معتبر نیست.']];
        }
        if (!$invoice) {
            $merchant = getSystemSetting($pdo, 'zarinpal_merchant_id', '');
            $sandbox = getSystemSetting($pdo, 'zarinpal_sandbox', '0') === '1';
            if ($merchant === '') {
                return [503, ['success' => false, 'message' => 'درگاه پرداخت تنظیم نشده است.']];
            }

            $number = 'INV-' . bin2hex(random_bytes(16));
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO invoices
                (invoice_num, user_id, client_id, client_order_id, amount_irr, description, callback_url, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
                ->execute([$number, $userId, $clientId, $orderId === '' ? null : $orderId, $amount, $description, $callback]);
            $invoiceId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO invoice_integrations (invoice_id, payment_kind, merchant_id, sandbox, request_key, request_hash, direct_checkout)
                VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$invoiceId, $kind, $merchant, (int)$sandbox, $requestKey, $requestHash, (int)$directCheckout]);
            recordInvoiceEvent($pdo, $invoiceId, 'issuance_started');
            $pdo->commit();
            $invoice = findInvoice($pdo, $number);
        }

        if (empty($invoice['authority']) && $invoice['status'] === 'pending') {
            $number = $invoice['invoice_num'];
            $invoiceId = (int)$invoice['id'];
            $result = requestZarinPalPayment($invoice['merchant_id'], $amount, $description,
                $base . '/callback_zarinpal.php?invoice=' . $number, (bool)$invoice['sandbox']);
            if (!$result['success']) {
                recordInvoiceEvent($pdo, $invoiceId, 'issuance_failed', isset($result['error_code']) ? (string)(int)$result['error_code'] : null);
                return [502, ['success' => false, 'message' => 'درگاه نتوانست فاکتور را صادر کند. همین درخواست را دوباره بررسی کنید.']];
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE invoices SET authority = ?, expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE)
                WHERE id = ? AND authority IS NULL")->execute([$result['authority'], $invoiceId]);
            recordInvoiceEvent($pdo, $invoiceId, 'issued');
            $pdo->commit();
        }

        $invoice = findInvoice($pdo, $invoice['invoice_num']);
        $status = invoiceStatus($invoice);
        $payable = $status === 'pending' && !empty($invoice['authority']);
        $invoiceUrl = $base . '/pay.php?invoice=' . rawurlencode($invoice['invoice_num']);
        return [200, [
            'success' => true,
            'invoice_num' => $invoice['invoice_num'],
            'authority' => $invoice['authority'],
            'amount_irr' => (int)$invoice['amount_irr'],
            'amount_toman' => intdiv((int)$invoice['amount_irr'], 10),
            'expires_at' => $invoice['expires_at'],
            'status' => $status,
            'reused' => $reused,
            'payable' => $payable,
            'remaining_seconds' => $payable ? (int)$invoice['remaining_seconds'] : 0,
            'time_limit_seconds' => $payable ? (int)$invoice['remaining_seconds'] : 0,
            'payment_url' => $payable ? ($directCheckout ? invoiceGatewayUrl($invoice, $pdo) : $invoiceUrl) : null,
            'invoice_url' => $invoiceUrl,
            'zaringate_url' => $payable ? $invoiceUrl . '&gateway=zaringate' : null,
        ]];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$requestKey]);
            if ($orderLock !== null) $release->execute([$orderLock]);
        } catch (Throwable $e) {
            error_log('Could not release invoice creation lock.');
        }
    }
}
