<?php
if (!defined('VENUX_CORE')) define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/wallet.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'POST' && !($method === 'GET' && ($_GET['action'] ?? '') === 'balance')) {
    $allow = ($_GET['action'] ?? '') === 'balance' ? 'GET, POST' : 'POST';
    header('Allow: ' . $allow);
    apiError(405, $allow === 'POST' ? 'POST required' : 'GET or POST required');
}
$data = defined('CORE_SYSTEM_CLIENT') ? $payload : ($method === 'GET' ? $_GET : apiRequestBody());
$action = $data['action'] ?? $_GET['action'] ?? '';
if (!in_array($action, ['deposit', 'withdraw', 'balance', 'transaction_status', 'transactions'], true)) {
    apiError(400, 'Invalid wallet action');
}
try {
    $client = defined('CORE_SYSTEM_CLIENT') ? CORE_SYSTEM_CLIENT : integrationClient('wallet.' . $action);
    if (!$client && $method === 'GET') {
        $pdo = getDBConnection();
        $authenticatedUser = activeCoreUserId($pdo, coreBearerToken());
        if ($authenticatedUser === null) apiError(401, 'User token required');
        $userId = apiListUserId($data, $authenticatedUser);
        apiResponse(200, ['success' => true, 'user_id' => $userId, 'balance_irr' => coreWalletBalance($pdo, $userId)]);
    }
    if (!$client && $action !== 'transactions') apiError(403, 'Service permission required');
    if ($action === 'transaction_status') {
        $reference = $data['reference_id'] ?? null;
        if (!is_string($reference) || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $reference)) {
            apiError(400, 'Invalid reference_id');
        }
        $receipt = coreWalletReceipt(getDBConnection(), $client['id'], $reference);
        if ($receipt === null) apiResponse(404, ['success' => false, 'error_code' => 'TRANSACTION_NOT_FOUND']);
        apiResponse(200, ['success' => true] + $receipt);
    }
    if ($action === 'transactions') {
        $pdo = getDBConnection();
        $authenticatedUser = $client ? null : activeCoreUserId($pdo, coreBearerToken());
        if (!$client && $authenticatedUser === null) apiError(403, 'Wallet history permission required');
        $userId = apiListUserId($data, $authenticatedUser);
        $limit = apiPositiveInteger($data['limit'] ?? 50, 'limit', 100);
        $beforeId = isset($data['before_id']) ? apiPositiveInteger($data['before_id'], 'before_id') : null;
        $type = $data['type'] ?? null;
        if ($type !== null && (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $type))) {
            apiError(400, 'Invalid type');
        }
        foreach (['from', 'to'] as $field) {
            $date = $data[$field] ?? null;
            if ($date !== null && (!is_string($date)
                || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]))) {
                apiError(400, 'Invalid ' . $field);
            }
        }
        if (isset($data['from'], $data['to']) && $data['from'] >= $data['to']) {
            apiError(400, 'Invalid date range');
        }
        apiResponse(200, ['success' => true] + coreWalletHistory($pdo, $userId, $client['id'] ?? null, $beforeId, $limit, $data));
    }
    $userId = apiPositiveInteger($data['user_id'] ?? null, 'user_id');
    if ($action === 'balance') {
        apiResponse(200, ['success'=>true, 'user_id'=>$userId, 'balance_irr'=>coreWalletBalance(getDBConnection(), $userId)]);
    }
    $amount = apiPositiveInteger($data['amount_irr'] ?? null, 'amount_irr');
    if (!is_string($data['reference_id'] ?? null) || !is_string($data['description'] ?? null)) {
        apiError(400, 'Reference and description required');
    }
    $result = coreWalletTransfer(getDBConnection(), $client['id'], $action, $userId,
        $amount, $data['reference_id'], trim($data['description']));
    apiResponse($result['success'] ? 200 : 409, $result);
} catch (DomainException $error) {
    $status = match ($error->getMessage()) {
        'INVALID_REQUEST' => 400,
        'WALLET_NOT_FOUND' => 404,
        default => 409,
    };
    apiResponse($status, ['success'=>false, 'error_code'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Wallet request failed: ' . get_class($error) . ' ' . $error->getCode());
    apiError(503, 'Wallet temporarily unavailable');
}
