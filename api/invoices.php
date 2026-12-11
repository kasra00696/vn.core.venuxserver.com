<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/invoice_payment.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function createInvoice(PDO $pdo, array $client, array $data): array
{
    foreach (['description', 'callback_url', 'client_order_id', 'idempotency_key', 'payment_kind', 'user_token', 'token'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            apiError(400, 'نوع یکی از فیلدهای فاکتور نامعتبر است.');
        }
    }
    $amount = filter_var($data['amount_irr'] ?? null, FILTER_VALIDATE_INT);
    $description = trim((string)($data['description'] ?? '')) ?: 'پرداخت سفارش در ونوکس سرور';
    $callback = trim((string)($data['callback_url'] ?? ''));
    $orderId = trim((string)($data['client_order_id'] ?? ''));
    $key = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? $orderId));
    $kind = (string)($data['payment_kind'] ?? 'order');
    $token = trim((string)($data['user_token'] ?? $data['token'] ?? ''));
    $userId = $token === '' ? null : activeCoreUserId($pdo, $token);

    if ($token !== '' && $userId === null) {
        apiError(401, 'توکن کاربر نامعتبر است.');
    }
    if ($amount === false || $amount < 10000 || $amount % 10 !== 0
        || !in_array($kind, ['order', 'wallet_topup'], true)
        || mb_strlen($description) > 250 || mb_strlen($orderId) > 64
        || $key === '' || strlen($key) > 128 || strlen($callback) > 2048) {
        apiError(400, 'مبلغ ریالی، نوع پرداخت، توضیحات یا شناسه تکرار فاکتور نامعتبر است.');
    }
    if ($kind === 'wallet_topup' && (!$userId || !in_array('wallet.topup', $client['permissions'], true))) {
        apiError(403, 'شارژ کیف پول به مجوز سرویس و حساب فعال نیاز دارد.');
    }
    if (!integrationCallbackAllowed($client, 'payment_callbacks', $callback)) {
        apiError(400, 'نشانی بازگشت برای این سرویس ثبت نشده است.');
    }

    $requestKey = hash('sha256', $client['id'] . ':' . $key);
    $requestHash = hash('sha256', json_encode(
        [$amount, $description, $callback, $orderId, $kind, $userId],
        JSON_THROW_ON_ERROR
    ));
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $lock->execute([$requestKey]);
    if ((int)$lock->fetchColumn() !== 1) {
        return [409, ['success' => false, 'message' => 'درخواست این فاکتور در حال رسیدگی است.']];
    }

    try {
        $stmt = $pdo->prepare('SELECT i.*, m.request_hash
            FROM invoice_integrations m JOIN invoices i ON i.id = m.invoice_id WHERE m.request_key = ?');
        $stmt->execute([$requestKey]);
        $invoice = $stmt->fetch();
        if ($invoice && !hash_equals($invoice['request_hash'], $requestHash)) {
            return [409, ['success' => false, 'message' => 'این کلید قبلاً با اطلاعات دیگری ثبت شده است.']];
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
            $result = requestZarinPalPayment($merchant, $amount, $description, $base . '/callback_zarinpal.php?invoice=' . $number, $sandbox);
            if (!$result['success']) {
                return [502, ['success' => false, 'message' => 'درگاه نتوانست فاکتور را صادر کند.']];
            }

            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO invoices
                (invoice_num, user_id, client_id, client_order_id, amount_irr, description, callback_url, authority, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))")
                ->execute([$number, $userId, $client['id'], $orderId === '' ? null : $orderId, $amount, $description, $callback, $result['authority']]);
            $invoiceId = $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO invoice_integrations (invoice_id, payment_kind, merchant_id, sandbox, request_key, request_hash)
                VALUES (?, ?, ?, ?, ?, ?)')->execute([$invoiceId, $kind, $merchant, (int)$sandbox, $requestKey, $requestHash]);
            $pdo->commit();
            $invoice = findInvoice($pdo, $number);
        }

        $invoiceUrl = $base . '/pay.php?invoice=' . rawurlencode($invoice['invoice_num']);
        return [200, [
            'success' => true,
            'invoice_num' => $invoice['invoice_num'],
            'authority' => $invoice['authority'],
            'amount_irr' => (int)$invoice['amount_irr'],
            'amount_toman' => intdiv((int)$invoice['amount_irr'], 10),
            'expires_at' => $invoice['expires_at'],
            'time_limit_seconds' => 600,
            'payment_url' => $invoiceUrl,
            'invoice_url' => $invoiceUrl,
            'zaringate_url' => $invoiceUrl . '&gateway=zaringate',
        ]];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$requestKey]);
        } catch (Throwable $e) {
            error_log('Could not release invoice creation lock.');
        }
    }
}

$pdo = getDBConnection();
$body = json_decode(file_get_contents('php://input'), true);
$input = array_replace($_POST, is_array($body) ? $body : []);
$data = array_replace($_GET, $input);
$action = $data['action'] ?? '';

try {
    if ($action === 'create') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Allow: POST');
            apiError(405, 'صدور فاکتور با POST انجام می‌شود.');
        }
        $client = integrationClient('invoices.create');
        if (!$client) {
            apiError(401, 'اعتبارنامه سرویس مجاز لازم است.');
        }
        if (!VenuxModuleManager::isModuleEnabled('payment_zarinpal')) {
            apiError(503, 'صدور فاکتور موقتاً غیرفعال است.');
        }
        [$status, $response] = createInvoice($pdo, $client, $input);
        apiResponse($status, $response);
    }

    if (!in_array($action, ['status', 'verify'], true)) {
        apiError(400, 'عملیات فاکتور نامعتبر است.');
    }
    $client = integrationClient('invoices.read');
    $userId = activeCoreUserId($pdo, coreBearerToken());
    if (!$client && $userId === null) {
        apiError(401, 'احراز هویت برای استعلام فاکتور لازم است.');
    }
    $number = $data['invoice_num'] ?? $data['invoice'] ?? '';
    $authority = $data['authority'] ?? '';
    if (!is_string($number) || !is_string($authority)) {
        apiError(400, 'نوع شناسه فاکتور نامعتبر است.');
    }
    $number = trim($number);
    $authority = trim($authority);
    if ($number === '' && $authority === '') {
        apiError(400, 'شماره فاکتور یا شناسه درگاه لازم است.');
    }
    $invoice = findInvoice($pdo, $number, $authority);
    if (!$invoice || !(($client && $invoice['client_id'] === $client['id'])
        || ($userId !== null && (string)$userId === (string)$invoice['user_id']))) {
        apiError(404, 'فاکتور یافت نشد.');
    }

    $status = invoiceStatus($invoice);
    apiResponse(200, [
        'success' => true,
        'invoice_num' => $invoice['invoice_num'],
        'client_order_id' => $invoice['client_order_id'],
        'amount_irr' => (int)$invoice['amount_irr'],
        'status' => $status,
        'payment_ref_id' => $invoice['payment_ref_id'],
        'expires_at' => $invoice['expires_at'],
        'paid_at' => $invoice['paid_at'],
        'is_expired' => $status === 'expired',
    ]);
} catch (Throwable $e) {
    error_log('Invoice API: ' . $e->getMessage());
    apiError(503, 'سرویس فاکتور موقتاً در دسترس نیست.');
}
