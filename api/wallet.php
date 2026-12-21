<?php
define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/integrations.php';
require_once __DIR__ . '/../includes/wallet.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    apiError(405, 'POST required');
}
$body = json_decode(file_get_contents('php://input'), true, 32, JSON_BIGINT_AS_STRING);
$data = is_array($body) ? $body : $_POST;
$action = $data['action'] ?? $_GET['action'] ?? '';
if (!in_array($action, ['deposit', 'withdraw'], true)) apiError(400, 'Invalid wallet action');
$client = integrationClient('wallet.' . $action);
if (!$client) apiError(403, 'Service permission required');

foreach (['user_id', 'amount_irr'] as $field) {
    $value = $data[$field] ?? null;
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)
        || filter_var($value, FILTER_VALIDATE_INT) === false) apiError(400, 'Invalid ' . $field);
}
if (!is_string($data['reference_id'] ?? null) || !is_string($data['description'] ?? null)) {
    apiError(400, 'Reference and description required');
}
try {
    $result = coreWalletTransfer(getDBConnection(), $client['id'], $action, (int)$data['user_id'],
        (int)$data['amount_irr'], $data['reference_id'], trim($data['description']));
    apiResponse($result['success'] ? 200 : 409, $result);
} catch (DomainException $error) {
    $status = match ($error->getMessage()) {
        'INVALID_REQUEST' => 400,
        'WALLET_NOT_FOUND' => 404,
        default => 409,
    };
    apiResponse($status, ['success'=>false, 'error_code'=>$error->getMessage()]);
} catch (Throwable $error) {
    error_log('Wallet posting failed: ' . get_class($error) . ' ' . $error->getCode());
    apiError(503, 'Wallet temporarily unavailable');
}
