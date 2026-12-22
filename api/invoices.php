<?php

if (!defined('VENUX_CORE')) define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/invoice_creation.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function createInvoice(PDO $pdo, array $client, array $data): array
{
    foreach (['description', 'callback_url', 'client_order_id', 'idempotency_key', 'payment_kind', 'user_token', 'token'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            apiError(400, 'نوع یکی از فیلدهای فاکتور نامعتبر است.');
        }
    }
    $rawAmount = $data['amount_irr'] ?? null;
    $amount = is_int($rawAmount) || is_string($rawAmount) ? filter_var($rawAmount, FILTER_VALIDATE_INT) : false;
    $description = trim((string)($data['description'] ?? '')) ?: 'پرداخت سفارش در ونوکس سرور';
    $callback = trim((string)($data['callback_url'] ?? ''));
    $orderId = trim((string)($data['client_order_id'] ?? ''));
    $key = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? $orderId));
    $kind = (string)($data['payment_kind'] ?? 'order');
    $token = trim((string)($data['user_token'] ?? $data['token'] ?? ''));
    if (defined('CORE_SYSTEM_CLIENT') && $token !== '') {
        apiError(400, 'Use user_id for system invoices');
    }
    $userId = defined('CORE_SYSTEM_CLIENT') ? CORE_SYSTEM_USER : ($token === '' ? null : activeCoreUserId($pdo, $token));

    if ($token !== '' && $userId === null) {
        apiError(401, 'توکن کاربر نامعتبر است.');
    }
    if ($amount === false || $amount < 10000 || $amount % 10 !== 0
        || !in_array($kind, ['order', 'wallet_topup'], true)
        || mb_strlen($description) > 250 || mb_strlen($orderId) > 64
        || $key === '' || strlen($key) > 128 || strlen($callback) > 2048) {
        apiError(400, 'مبلغ ریالی، نوع پرداخت، توضیحات یا شناسه تکرار فاکتور نامعتبر است.');
    }
    if ($kind === 'wallet_topup' && (!$userId || !in_array('wallet.topup', $client['permissions'] ?? [], true))) {
        apiError(403, 'شارژ کیف پول به مجوز سرویس و حساب فعال نیاز دارد.');
    }
    $internal = defined('CORE_SYSTEM_CLIENT') && $client['id'] === 'system.admin' && $callback === '';
    if (!$internal && !integrationCallbackAllowed($client, 'payment_callbacks', $callback)) {
        apiError(400, 'نشانی بازگشت برای این سرویس ثبت نشده است.');
    }

    return issueInvoice($pdo, $client['id'], $userId, $amount, $description, $callback, $orderId, $key, $kind);
}

function listUserInvoices(PDO $pdo, array $data): array
{
    $client = defined('CORE_SYSTEM_CLIENT') ? CORE_SYSTEM_CLIENT : integrationClient('invoices.list');
    $authenticatedUser = $client ? null : activeCoreUserId($pdo, coreBearerToken());
    if (!$client && $authenticatedUser === null) apiError(401, 'احراز هویت برای فهرست فاکتورها لازم است.');
    $userId = apiListUserId($data, $authenticatedUser);
    $limit = apiPositiveInteger($data['limit'] ?? 50, 'limit', 100);
    $where = ['user_id = ?'];
    $params = [$userId];
    if ($client) {
        $where[] = 'BINARY client_id = BINARY ?';
        $params[] = $client['id'];
    }
    if (isset($data['before_id'])) {
        $where[] = 'id < ?';
        $params[] = apiPositiveInteger($data['before_id'], 'before_id');
    }
    $predicates = implode(' AND ', $where);
    $fetchCount = $limit + 1;
    $query = $pdo->prepare("SELECT id, invoice_num, client_order_id, amount_irr, description, status, authority,
            payment_ref_id, created_at, expires_at, paid_at, (expires_at <= NOW()) AS checkout_expired
        FROM invoices WHERE {$predicates} ORDER BY id DESC LIMIT {$fetchCount}");
    $query->execute($params);
    [$rows, $next] = apiCursorPage($query->fetchAll(), $limit);
    $invoices = array_map(static fn(array $row): array => [
        'invoice_num' => $row['invoice_num'],
        'client_order_id' => $row['client_order_id'],
        'amount_irr' => (int)$row['amount_irr'],
        'description' => $row['description'],
        'status' => invoiceStatus($row),
        'payment_ref_id' => $row['payment_ref_id'],
        'created_at' => $row['created_at'],
        'expires_at' => $row['expires_at'],
        'paid_at' => $row['paid_at'],
    ], $rows);
    return ['success' => true, 'user_id' => $userId, 'invoices' => $invoices, 'next_before_id' => $next];
}

$input = defined('CORE_SYSTEM_CLIENT') ? $payload : apiRequestBody();
$data = array_replace($_GET, $input);
$action = $data['action'] ?? '';

try {
    $pdo = getDBConnection();
    if ($action === 'create') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Allow: POST');
            apiError(405, 'صدور فاکتور با POST انجام می‌شود.');
        }
        $client = defined('CORE_SYSTEM_CLIENT') ? CORE_SYSTEM_CLIENT : integrationClient('invoices.create');
        if (!$client || $client['id'] === CORE_WALLET_CLIENT) {
            apiError(401, 'اعتبارنامه سرویس مجاز لازم است.');
        }
        if (!VenuxModuleManager::isModuleEnabled('payment_zarinpal')) {
            apiError(503, 'صدور فاکتور موقتاً غیرفعال است.');
        }
        [$status, $response] = createInvoice($pdo, $client, $input);
        if ($status===200) coreClientSeen($pdo,$client['id']);
        apiResponse($status, $response);
    }

    if ($action === 'list') {
        if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            apiError(405, 'فهرست فاکتورها با GET یا POST دریافت می‌شود.');
        }
        apiResponse(200, listUserInvoices($pdo, $data));
    }
    if (!in_array($action, ['status', 'verify'], true)) {
        apiError(400, 'عملیات فاکتور نامعتبر است.');
    }
    $client = defined('CORE_SYSTEM_CLIENT') ? CORE_SYSTEM_CLIENT : integrationClient('invoices.read');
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
        if ($action !== 'status' || !isset($data['client_order_id'])) {
            apiError(400, 'شماره فاکتور یا شناسه درگاه لازم است.');
        }
        if (!$client) apiError(403, 'اعتبارنامه سرویس برای استعلام با شناسه سفارش لازم است.');
        $orderId = $data['client_order_id'];
        if (!is_string($orderId) || trim($orderId) === '' || mb_strlen($orderId) > 64) {
            apiError(400, 'شناسه سفارش نامعتبر است.');
        }
        $orderId = trim($orderId);
        $lookup = $pdo->prepare('SELECT invoice_num FROM invoices
            WHERE client_id = ? AND client_order_id = ?
                AND BINARY client_id = BINARY ? AND BINARY client_order_id = BINARY ?
            ORDER BY id DESC LIMIT 2');
        $lookup->execute([$client['id'], $orderId, $client['id'], $orderId]);
        $matches = $lookup->fetchAll(PDO::FETCH_COLUMN);
        if (!$matches) apiError(404, 'فاکتور یافت نشد.');
        if (count($matches) > 1) {
            apiResponse(409, ['success' => false, 'error_code' => 'AMBIGUOUS_CLIENT_ORDER_ID']);
        }
        $number = $matches[0];
    }
    $invoice = findInvoice($pdo, $number, $authority);
    if (!$invoice || ($authority !== '' && $invoice['authority'] !== $authority)
        || !(($client && $invoice['client_id'] === $client['id'])
        || ($userId !== null && (string)$userId === (string)$invoice['user_id']))) {
        apiError(404, 'فاکتور یافت نشد.');
    }

    if ($action === 'verify' && $_SERVER['REQUEST_METHOD'] === 'POST'
        && $client && $client['id'] === $invoice['client_id'] && !empty($invoice['authority'])) {
        $invoice = verifyInvoicePayment($pdo, $invoice) ?? findInvoice($pdo, $invoice['invoice_num']) ?? $invoice;
    }
    $events = $pdo->prepare("SELECT event FROM invoice_events WHERE invoice_id = ?
        AND event IN ('gateway_unavailable', 'not_confirmed', 'gateway_review', 'settled') ORDER BY id DESC LIMIT 1");
    $events->execute([$invoice['id']]);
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
        'verification_status' => $events->fetchColumn() ?: null,
    ]);
} catch (Throwable $e) {
    coreIncident($pdo,'invoice.api',$e);
    apiError(503, 'سرویس فاکتور موقتاً در دسترس نیست.');
}
