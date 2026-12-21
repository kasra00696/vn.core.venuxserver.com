<?php
define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/system_keys.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    apiError(405, 'POST required');
}
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
    apiError(415, 'JSON required');
}
$payload = json_decode(file_get_contents('php://input'), true, 32);
$resource = $_GET['resource'] ?? null;
$action = $payload['action'] ?? null;
if (count($_GET) !== 1 || !is_string($resource) || !in_array($action, SYSTEM_ACTIONS[$resource] ?? [], true)) {
    apiError(400, 'Invalid system operation');
}
$target = isset($payload['user_id']) ? apiPositiveInteger($payload['user_id'], 'user_id') : null;
try {
    $pdo = getDBConnection();
    $operation = $resource . '.' . $action;
    $systemClient = authorizeSystemRequest($pdo, $operation, $target);
    if (in_array($operation, ['invoices.create', 'invoices.list', 'wallet.transactions'], true)) {
        if (!$target) apiError(400, 'user_id required');
        $active = $pdo->prepare("SELECT id FROM users WHERE id=? AND status='active'");
        $active->execute([$target]);
        if (!$active->fetchColumn()) apiError(404, 'Active user not found');
    }
    define('CORE_SYSTEM_CLIENT', $systemClient);
    define('CORE_SYSTEM_USER', $target);
    $routes = [
        'wallet' => '/wallet.php',
        'invoices' => '/invoices.php',
    ];
    require __DIR__ . $routes[$resource];
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('System API: ' . get_class($error) . ' ' . $error->getCode());
    apiError(503, 'System API unavailable');
}
