<?php
/**
 * Venux Core - Asynchronous User Search API (برای هندل ده‌ها هزار کاربر)
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isAdminLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

if (!hasAdminPermission('users.view') && !hasAdminPermission('finance.view')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
if ($query === '' || mb_strlen($query) > 191) {
    echo json_encode([]);
    exit;
}

$pdo = getDBConnection();
$like = "%{$query}%";

$stmt = $pdo->prepare("
    SELECT u.id, u.username, u.display_name, u.phone, COALESCE(w.balance_irr, 0) as balance_irr
    FROM users u
    LEFT JOIN wallets w ON u.id = w.user_id
    WHERE u.username LIKE ? OR u.phone LIKE ? OR u.email LIKE ? OR u.display_name LIKE ?
    ORDER BY u.id DESC
    LIMIT 12
");
$stmt->execute([$like, $like, $like, $like]);
$users = $stmt->fetchAll();

echo json_encode($users, JSON_UNESCAPED_UNICODE);
