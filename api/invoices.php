<?php

define('VENUX_CORE', true);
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

    return issueInvoice($pdo, $client['id'], $userId, $amount, $description, $callback, $orderId, $key, $kind);
}

$pdo = getDBConnection();
$body = json_decode(file_get_contents('php://input'), true);
$input = array_replace($_POST, is_array($body) ? $body : []);
$data = array_replace($_GET, $input);
$action = $data['action'] ?? '';

try {
    if (is_string($action) && preg_match('/^wallet_renewal_(enable|disable|charge|verify)$/D', $action, $match)) {
        require_once __DIR__ . '/../includes/wallet_renewals.php';
        coreWalletRenewalRequest($pdo, $match[1], $input);
    }
    if (in_array($action, ['service_refund', 'service_refund_preview', 'resize_refund', 'resize_refund_preview'], true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'POST required');
        $client = integrationClient('invoices.refund');
        if (!$client) apiError(403, 'Service permission required');
        require_once __DIR__ . '/../includes/invoice_refund.php';
        try {
            apiResponse(200, refundServiceInvoice($pdo, $client['id'],
                is_string($input['invoice_num'] ?? null) ? $input['invoice_num'] : '',
                (int)filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT),
                (int)filter_var($input['amount_irr'] ?? null, FILTER_VALIDATE_INT), str_ends_with($action, '_preview'),
                str_starts_with($action, 'resize_') ? (is_string($input['resize_key'] ?? null) ? $input['resize_key'] : '') : null));
        } catch (DomainException $error) {
            apiResponse(409, ['success' => false, 'error_code' => $error->getMessage()]);
        }
    }
    if (is_string($action) && preg_match('/^wallet_(reserve|capture|release|refund|deduct)$/D',$action,$match)) {
        require_once __DIR__ . '/../includes/wallet_orders.php';
        coreWalletRequest($pdo,$match[1],$input);
    }
    if ($action === 'create') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Allow: POST');
            apiError(405, 'صدور فاکتور با POST انجام می‌شود.');
        }
        $client = integrationClient('invoices.create');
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
