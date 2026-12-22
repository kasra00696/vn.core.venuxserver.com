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

$smsSearch = ($_GET['scope'] ?? '') === 'sms';
$allowed = $smsSearch
    ? hasAdminPermission('sms.view') && hasAdminPermission('sms.send')
    : hasAdminPermission('users.view') || hasAdminPermission('finance.view');
if (!$allowed) {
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
$like = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

$sql = $smsSearch ? "
    SELECT u.id, u.username, u.display_name, u.phone
    FROM users u
    WHERE u.phone IS NOT NULL AND u.phone <> ''
      AND (u.username LIKE ? ESCAPE '!' OR u.phone LIKE ? ESCAPE '!' OR u.display_name LIKE ? ESCAPE '!')
    ORDER BY u.id DESC
    LIMIT 12
" : "
    SELECT u.id, u.username, u.display_name, u.phone, COALESCE(w.balance_irr, 0) AS balance_irr,
           CAST(COALESCE(w.balance_irr, 0) AS CHAR) AS exact_balance_irr
    FROM users u
    LEFT JOIN wallets w ON u.id = w.user_id
    WHERE u.username LIKE ? ESCAPE '!' OR u.phone LIKE ? ESCAPE '!'
       OR u.email LIKE ? ESCAPE '!' OR u.display_name LIKE ? ESCAPE '!'
    ORDER BY u.id DESC
    LIMIT 12
";
$stmt = $pdo->prepare($sql);
$stmt->execute($smsSearch ? [$like, $like, $like] : [$like, $like, $like, $like]);
$users = $stmt->fetchAll();

echo json_encode($users, JSON_UNESCAPED_UNICODE);
