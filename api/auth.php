<?php
/**
 * Venux Core - Central Authentication API
 * اندپوینت رسمی API برای احراز هویت متمرکز، اعتبارسنجی توکن و ویرایش مشخصات پروفایل کاربران
 */

define('VENUX_CORE', true);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// پشتیبانی کامل از CORS برای اتصال انواع وب‌سایت‌ها، اپلیکیشن‌ها و سرورها
header("Access-Control-Allow-Origin: *");
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/sso_browser_handoff.php';
$pdo = getDBConnection();

// خواندن بدنه JSON و ادغام با پارامترهای درخواست
$rawInput = file_get_contents('php://input');
$jsonBody = json_decode($rawInput, true);
$input = array_replace($_POST, is_array($jsonBody) ? $jsonBody : []);
$data = array_replace($_GET, $input);
$action = $data['action'] ?? '';
if (in_array($action, ['login', 'register', 'update_profile', 'logout', 'exchange_code'], true)
    && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    apiError(405, 'این عملیات با POST انجام می‌شود.');
}
$bodyToken = $input['token'] ?? '';
$token = coreBearerToken() ?: (is_string($bodyToken) ? trim($bodyToken) : '');

switch ($action) {
    case 'exchange_code':
        $usePkce = array_key_exists('code_verifier', $input);
        $verifier = $usePkce ? $input['code_verifier'] : null;
        if ($usePkce && !is_string($verifier)) {
            apiError(400, 'درخواست تبادل کد نامعتبر است.');
        }
        $clientId = $input['client_id'] ?? '';
        $client = $usePkce
            ? (is_string($clientId) ? ssoPkceClient($clientId) : null)
            : integrationClient('sso.exchange');
        if (!$client) {
            apiError(401, 'اعتبارنامه سرویس مجاز لازم است.');
        }
        try {
            $code = $input['code'] ?? '';
            $redirect = $input['redirect_uri'] ?? '';
            $result = is_string($code) && is_string($redirect)
                ? exchangeSsoCode($pdo, $client, $code, $redirect, $verifier)
                : null;
        } catch (Throwable $e) {
            error_log('SSO exchange: ' . $e->getMessage());
            apiError(503, 'تبادل کد ورود موقتاً در دسترس نیست.');
        }
        if (!$result) {
            apiError(400, 'کد ورود نامعتبر، مصرف‌شده یا منقضی است.');
        }
        apiResponse(200, ['success' => true, 'token_data' => $result]);

    case 'login':
        $handoff = ssoHandoffRequest($input);
        $identifier = $input['identifier'] ?? $input['username'] ?? '';
        $password = $input['password'] ?? '';
        if (!is_string($identifier) || !is_string($password)) {
            apiError(400, 'اطلاعات ورود نامعتبر است.');
        }
        $identifier = trim($identifier);
        $res = attemptClientLogin($pdo, $identifier, $password);
        http_response_code($res['success'] ? 200 : 401);
        echo json_encode(attachSsoHandoff($pdo, $res, $handoff), JSON_UNESCAPED_UNICODE);
        break;

    case 'register':
        $handoff = ssoHandoffRequest($input);
        $res = attemptClientRegister($pdo, $input);
        http_response_code($res['success'] ? 201 : 400);
        echo json_encode(attachSsoHandoff($pdo, $res, $handoff), JSON_UNESCAPED_UNICODE);
        break;

    case 'profile':
    case 'verify_token':
        if (empty($token)) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن احراز هویت در درخواست یافت نشد.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT t.*, u.id as user_id, u.uuid, u.username, u.display_name, u.phone, u.email, u.is_verified, u.status, COALESCE(w.balance_irr, 0) as balance_irr
            FROM user_tokens t
            JOIN users u ON t.user_id = u.id
            LEFT JOIN wallets w ON u.id = w.user_id
            WHERE t.token = ? AND t.expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $tokData = $stmt->fetch();

        if (!$tokData || $tokData['status'] !== 'active') {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن نامعتبر یا منقضی شده است.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // اطمینان از وجود کیف پول در دیتابیس
        $userId = (int)$tokData['user_id'];
        $userBalance = (int)$tokData['balance_irr'];

        $transactions = [];
        if ($action === 'profile') {
            $history = $pdo->prepare('SELECT t.amount, t.balance_after, t.type, t.service_source, t.reference_id, t.created_at
                FROM wallet_transactions t JOIN wallets w ON w.id = t.wallet_id
                WHERE w.user_id = ? ORDER BY t.id DESC LIMIT 50');
            $history->execute([$userId]);
            $transactions = $history->fetchAll();
        }

        // به‌روزرسانی زمان آخرین استفاده از توکن
        $pdo->prepare("UPDATE user_tokens SET last_used_at = NOW() WHERE id = ?")->execute([$tokData['id']]);

        echo json_encode([
            'success' => true,
            'user'    => [
                'id'           => $userId,
                'uuid'         => $tokData['uuid'],
                'username'     => $tokData['username'],
                'display_name' => $tokData['display_name'] ?: $tokData['username'],
                'phone'        => $tokData['phone'],
                'email'        => $tokData['email'],
                'is_verified'  => (bool)$tokData['is_verified'],
                'balance_irr'  => $userBalance
            ],
            'expires_at' => $tokData['expires_at']
        ] + ($action === 'profile' ? ['transactions' => $transactions] : []), JSON_UNESCAPED_UNICODE);
        break;

    case 'update_profile':

        if (empty($token)) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن احراز هویت الزامی است.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $userId = activeCoreUserId($pdo, $token);
        if ($userId === null) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن منقضی یا نامعتبر است. مجدداً وارد شوید.'], JSON_UNESCAPED_UNICODE);
            exit;
        }



        // دریافت اطلاعات کنونی کاربر
        $currUserStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $currUserStmt->execute([$userId]);
        $currUser = $currUserStmt->fetch();
        if (!$currUser) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'کاربر یافت نشد.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        foreach (['display_name', 'email', 'phone'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                apiError(400, 'فرمت اطلاعات پروفایل نامعتبر است.');
            }
        }
        $displayName = trim($input['display_name'] ?? '');
        if (empty($displayName)) {
            $displayName = $currUser['display_name'] ?: $currUser['username'];
        }

        $emailInput = trim($input['email'] ?? '');
        $cleanEmail = ($emailInput !== '') ? $emailInput : ($currUser['email'] ?: null);

        $phoneInput = trim($input['phone'] ?? '');
        $cleanPhone = ($phoneInput !== '') ? $phoneInput : ($currUser['phone'] ?: null);

        if (mb_strlen($displayName) > 100
            || ($emailInput !== '' && !filter_var($emailInput, FILTER_VALIDATE_EMAIL))
            || ($phoneInput !== '' && !preg_match('/^09[0-9]{9}$/D', $phoneInput))) {
            apiError(400, 'فرمت نام، ایمیل یا شماره موبایل نامعتبر است.');
        }

        // بررسی یکتایی ایمیل در صورت تغییر
        if ($cleanEmail && $cleanEmail !== $currUser['email']) {
            $chkE = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $chkE->execute([$cleanEmail, $userId]);
            if ($chkE->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'این آدرس ایمیل قبلاً توسط کاربر دیگری ثبت شده است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        // بررسی یکتایی شماره موبایل در صورت تغییر
        if ($cleanPhone && $cleanPhone !== $currUser['phone']) {
            $chkP = $pdo->prepare("SELECT id FROM users WHERE phone = ? AND id != ?");
            $chkP->execute([$cleanPhone, $userId]);
            if ($chkP->fetch()) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'این شماره موبایل قبلاً توسط کاربر دیگری ثبت شده است.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $upStmt = $pdo->prepare("
            UPDATE users SET 
                display_name = ?,
                email = ?,
                phone = ?,
                updated_at = NOW()
            WHERE users.id = ? AND users.status = 'active' AND EXISTS (
                SELECT 1 FROM user_tokens t WHERE t.user_id = users.id AND t.token = ? AND t.expires_at > NOW()
            )
        ");
        try {
            $upStmt->execute([$displayName, $cleanEmail, $cleanPhone, $userId, $token]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                apiError(409, 'ایمیل یا شماره موبایل قبلاً ثبت شده است.');
            }
            throw $e;
        }
        if ($upStmt->rowCount() === 0 && activeCoreUserId($pdo, $token) === null) {
            apiError(401, 'نشست کاربر دیگر معتبر نیست.');
        }

        // ثبت لاگ ویرایش پروفایل در تاریخچه امنیتی کاربر
        logUserActivity($pdo, $userId, 'profile_updated', 'success', "اطلاعات پروفایل کاربر به‌روزرسانی گردید (نام نمایشی: {$displayName})");

        // دریافت اطلاعات تازه و موجودی کیف پول
        $userRow = $pdo->prepare("SELECT u.*, COALESCE(w.balance_irr, 0) as balance_irr FROM users u LEFT JOIN wallets w ON u.id = w.user_id WHERE u.id = ?");
        $userRow->execute([$userId]);
        $u = $userRow->fetch();

        echo json_encode([
            'success' => true,
            'message' => 'مشخصات شما با موفقیت در هسته مرکزی به‌روزرسانی شد.',
            'user'    => [
                'id'           => (int)$u['id'],
                'uuid'         => $u['uuid'],
                'username'     => $u['username'],
                'display_name' => $u['display_name'] ?: $u['username'],
                'phone'        => $u['phone'],
                'email'        => $u['email'],
                'is_verified'  => (bool)$u['is_verified'],
                'balance_irr'  => (int)$u['balance_irr']
            ]
        ], JSON_UNESCAPED_UNICODE);
        break;

    case 'logout':
        if ($token) {
            $pdo->prepare("DELETE FROM user_tokens WHERE token = ?")->execute([$token]);
        }
        echo json_encode(['success' => true, 'message' => 'توکن با موفقیت باطل شد.'], JSON_UNESCAPED_UNICODE);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'عملیات احراز هویت نامعتبر است.'], JSON_UNESCAPED_UNICODE);
        break;
}
