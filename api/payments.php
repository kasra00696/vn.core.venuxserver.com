<?php

if (!defined('VENUX_CORE')) define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/invoice_creation.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$system = defined('CORE_SYSTEM_CLIENT');
$method = $_SERVER['REQUEST_METHOD'];
$action = $system ? $payload['action'] : ($_GET['action'] ?? '');
$expectedMethod = match ($action) {
    'purchase', 'topup' => 'POST',
    'status', 'list' => 'GET',
    default => null,
};
if ($expectedMethod === null) apiError(400, 'Invalid payment action');
if (!$system && $method !== $expectedMethod) {
    header('Allow: ' . $expectedMethod);
    apiError(405, 'Method not allowed');
}
if (!$system && $method === 'POST' && apiContentType() !== 'application/json') {
    apiError(415, 'JSON required');
}
$data = $system ? $payload : ($method === 'GET' ? $_GET : apiRequestBody());

try {
    $pdo = getDBConnection();
    $userId = $system ? CORE_SYSTEM_USER : activeCoreUserId($pdo, coreBearerToken());
    if (!$system && !$userId) apiError(401, 'User token required');
    if (!$system && array_key_exists('user_id', $data)) apiListUserId($data, $userId);
    if ($action === 'purchase' && !$system) apiError(403, 'SYSTEM key required for purchases');

    if (in_array($action, ['purchase', 'topup'], true)) {
        if ($system) {
            if (!$userId) apiError(400, 'user_id required');
            $active = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND status = 'active'");
            $active->execute([$userId]);
            if (!$active->fetchColumn()) apiError(404, 'Active user not found');
        }

        $amount = apiPositiveInteger($data['amount_irr'] ?? null, 'amount_irr');
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $data['idempotency_key'] ?? null;
        $returnUrl = $data['return_url'] ?? '';
        $site = $data['client_id'] ?? '';
        $order = $action === 'purchase' ? ($data['order_id'] ?? '') : '';
        if ($amount < 10000 || $amount % 10 !== 0 ||
            !is_string($key) || !preg_match('/^[!-~]{1,128}$/D', $key) ||
            !is_string($returnUrl) || strlen($returnUrl) > 2048 ||
            !is_string($site) || !is_string($order) ||
            ($action === 'purchase' && (trim($order) === '' || mb_strlen($order) > 64))) {
            apiError(400, 'Invalid checkout details');
        }
        $order = trim($order);

        if ($system) {
            $client = CORE_SYSTEM_CLIENT;
        } elseif ($returnUrl === '' && $site === '') {
            $client = ['id' => CORE_WALLET_CLIENT];
        } else {
            $client = integrationClients()[$site] ?? [];
            $client['id'] = $site;
        }
        $walletReturn = $client['id'] === CORE_WALLET_CLIENT && $returnUrl === '' && $site === '';
        if (!$walletReturn && !integrationCallbackAllowed($client, 'payment_callbacks', $returnUrl)) {
            apiError(400, 'Return URL is not registered for this site');
        }
        if (!VenuxModuleManager::isModuleEnabled('payment_zarinpal')) apiError(503, 'Payments temporarily disabled');

        $kind = $action === 'purchase' ? 'order' : 'wallet_topup';
        $description = $action === 'purchase' ? 'پرداخت سفارش ونوکس' : 'شارژ کیف پول ونوکس';
        // Keep retry keys separate across callers, including users of the same connected site.
        $requestKey = ($system ? 'system:' : "user:$userId:") . $key;
        [$status, $response] = issueInvoice($pdo, $client['id'], $userId, $amount, $description, $returnUrl,
            $order, $requestKey, $kind, directCheckout: true);
        if ($status === 200) $response += ['type' => $action, 'order_id' => $order === '' ? null : $order];
        apiResponse($status, $response);
    }

    $filters = [];
    $params = [];
    if ($system) {
        $filters[] = 'BINARY i.client_id = BINARY ?';
        $params[] = CORE_SYSTEM_CLIENT['id'];
    }
    if ($userId !== null) {
        $filters[] = 'i.user_id = ?';
        $params[] = $userId;
    }
    $limit = 2;
    if ($action === 'status') {
        $number = $data['invoice_num'] ?? null;
        $order = $data['order_id'] ?? null;
        if (is_string($number) && $number !== '' && $order === null) {
            $filters[] = 'i.invoice_num = ?';
            $params[] = $number;
        } elseif ($system && $number === null && is_string($order) && trim($order) !== '' && mb_strlen($order) <= 64) {
            $filters[] = "(m.payment_kind = 'order' OR m.payment_kind IS NULL) AND i.client_order_id = ? AND BINARY i.client_order_id = BINARY ?";
            array_push($params, $order, $order);
        } else {
            apiError(400, 'Provide one supported payment identifier');
        }
    } else {
        $limit = apiPositiveInteger($data['limit'] ?? 50, 'limit', 100);
        if (isset($data['before_id'])) {
            $filters[] = 'i.id < ?';
            $params[] = apiPositiveInteger($data['before_id'], 'before_id');
        }
        if (isset($data['type'])) {
            $kind = match ($data['type']) {
                'purchase' => 'order',
                'topup' => 'wallet_topup',
                default => null,
            };
            if ($kind === null) apiError(400, 'Invalid payment type');
            $filters[] = 'm.payment_kind = ?';
            $params[] = $kind;
        }
        if (isset($data['status'])) {
            if (!in_array($data['status'], ['paid', 'pending', 'expired', 'failed', 'canceled'], true)) {
                apiError(400, 'Invalid payment status');
            }
            $filters[] = coreInvoiceFilter($data['status']);
        }
    }
    $where = implode(' AND ', $filters);
    $fetch = $action === 'list' ? $limit + 1 : $limit;
    $query = $pdo->prepare("SELECT i.id, i.invoice_num, i.client_order_id, i.amount_irr, i.status,
        i.created_at, i.expires_at, i.paid_at, i.payment_ref_id, i.authority, m.payment_kind,
        (i.expires_at <= NOW()) AS checkout_expired
        FROM invoices i LEFT JOIN invoice_integrations m ON m.invoice_id = i.id
        WHERE $where ORDER BY i.id DESC LIMIT $fetch");
    $query->execute($params);
    [$rows, $next] = apiCursorPage($query->fetchAll(), $limit);
    $payments = array_map(static fn(array $row): array => [
        'invoice_num' => $row['invoice_num'],
        'order_id' => $row['client_order_id'],
        'type' => match ($row['payment_kind']) {
            'order' => 'purchase', 'wallet_topup' => 'topup', default => null,
        },
        'status' => invoiceStatus($row),
        'amount_irr' => (int)$row['amount_irr'],
        'payment_ref_id' => $row['payment_ref_id'],
        'created_at' => $row['created_at'],
        'expires_at' => $row['expires_at'],
        'paid_at' => $row['paid_at'],
    ], $rows);
    if ($action === 'status') {
        if (!$payments) apiError(404, 'Payment not found');
        if (count($payments) > 1) apiResponse(409, ['success' => false, 'error_code' => 'AMBIGUOUS_ORDER_ID']);
        apiResponse(200, ['success' => true] + $payments[0]);
    }
    apiResponse(200, ['success' => true, 'payments' => $payments, 'next_before_id' => $next]);
} catch (Throwable $error) {
    if (isset($pdo)) coreIncident($pdo, 'payments.api', $error);
    apiError(503, 'Payments temporarily unavailable');
}
