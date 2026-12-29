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
header('X-Request-ID: '.coreRequestId());

$input = apiRequestBody();
$data = array_replace($_GET, $input);
$action = $data['action'] ?? '';
if (!is_string($action)) apiError(400, 'عملیات احراز هویت نامعتبر است.');
if (in_array($action, ['login', 'register', 'service_check', 'update_profile', 'logout', 'exchange_code',
        'sms_request', 'sms_verify', 'email_request', 'email_verify'], true)
    && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    apiError(405, 'این عملیات با POST انجام می‌شود.');
}
$bodyToken = $input['token'] ?? '';
$token = coreBearerToken() ?: (is_string($bodyToken) ? trim($bodyToken) : '');

function finishIdentityRequest(PDO $pdo, array $res, ?array $handoff, ?array $service, string $action): never
{
    $res = attachSsoHandoff($pdo, $res, $handoff);
    if ($res['success']) {
        $res['user'] = ssoClaims($res['user'], $service);
    }
    ssoEvent($pdo, $service['id'] ?? '', $action, $res['success'] ? 'ok' : ($res['error_code'] ?? 'failed'), $res['user']['id'] ?? null);
    $status = $action === 'register' ? 201 : 200;
    if (!$res['success']) $status = $action === 'login' ? 401 : 400;
    apiResponse($status, $res);
}

function identitySmsGatewayReady(PDO $pdo): bool
{
    return VenuxModuleManager::isModuleEnabled('sms_kavenegar')
        && getSystemSetting($pdo, 'kavenegar_status', '1') === '1'
        && trim(getSystemSetting($pdo, 'kavenegar_api_key', '')) !== '';
}

$pdo = getDBConnection();
set_exception_handler(static function (Throwable $e) use ($pdo): never {
    if ($pdo->inTransaction()) $pdo->rollBack();
    coreIncident($pdo, 'auth.api', $e);
    apiError(503, 'سرویس احراز هویت موقتاً در دسترس نیست.');
});
$service = null;
if (in_array($action, ['login','register'], true) && str_starts_with(coreAuthorizationHeader(), 'Service ')) {
    $service = integrationClient('sso.browser_session');
    if (!$service) apiError(401, 'سرویس مجاز نیست.');
}
switch ($action) {
    case 'service_check':
        $service = integrationClient('sso.browser_session');
        if (!$service) apiError(401, 'سرویس مجاز نیست.');
        $redirect = $input['redirect_uri'] ?? '';
        if (!is_string($redirect) || !ssoBrowserHandoffAllowed($service, $redirect)
            || ssoPkceClient($service['id']) === null) {
            apiError(403, 'نشانی بازگشت ورود برای این سرویس مجاز نیست.');
        }
        apiResponse(200, ['success' => true, 'sms_login_enabled' => !empty($service['sms_login']),
            'sms_gateway_ready' => identitySmsGatewayReady($pdo)]);
    case 'sms_request':
    case 'sms_verify':
        $service = integrationClient('sso.browser_session');
        if (!$service) {
            if (reserveCoreAttempt($pdo, 'sms-invalid-service-audit', coreClientIp(), 12, 600)) {
                ssoEvent($pdo, '', $action, 'service_unauthorized');
            }
            apiResponse(401, ['success'=>false,'error_code'=>'SMS_SERVICE_UNAUTHORIZED',
                'message'=>'Core اعتبارنامهٔ سرویس ورود پیامکی را نپذیرفت.']);
        }
        if (empty($service['sms_login'])) {
            ssoEvent($pdo, $service['id'], $action, 'disabled');
            apiResponse(403, ['success'=>false,'error_code'=>'SMS_LOGIN_DISABLED',
                'message'=>'ورود پیامکی برای این سرویس فعال نیست.']);
        }
        require_once __DIR__.'/../includes/sso_email.php';
        if (!identitySmsGatewayReady($pdo)) {
            ssoEvent($pdo, $service['id'], $action, 'gateway_unavailable');
            apiError(503,'ورود پیامکی موقتاً در دسترس نیست.');
        }
        if ($action === 'sms_request') {
            $phone = is_string($input['phone'] ?? null) ? corePhone($input['phone']) : '';
            if (!preg_match('/^09[0-9]{9}$/D',$phone)) {
                ssoEvent($pdo, $service['id'], $action, 'invalid_phone');
                apiError(400,'شمارهٔ موبایل معتبر وارد کنید.');
            }
            $request = requestSsoSms($pdo,$service,$phone);
            apiResponse(200,['success'=>true,'request_id'=>$request,'expires_in'=>180,'retry_after'=>60]);
        }
        $handoff = ssoHandoffRequest($input);
        if (!is_string($input['request_id'] ?? null) || !is_string($input['code'] ?? null)) {
            apiError(400,'شناسه و کد پیامک الزامی است.');
        }
        $res = verifySsoChallenge($pdo,$service,$input['request_id'],coreAsciiDigits(trim($input['code'])),$input['otp'] ?? null,true);
        finishIdentityRequest($pdo,$res,$handoff,$service,'login');
    case 'email_request':
    case 'email_verify':
        $service = integrationClient('sso.browser_session');
        if (empty($service['managed']) || !$service['email_login']) apiError(403,'ورود ایمیلی فعال نیست.');
        require_once __DIR__.'/../includes/sso_email.php';
        if ($action==='email_request') {
            $redirect = $input['redirect_uri'] ?? '';
            if (!is_string($redirect) || !ssoBrowserHandoffAllowed($service,$redirect)
                || !is_string($input['email'] ?? null)) apiError(400,'درخواست نامعتبر است.');
            $request = requestSsoEmail($pdo,$service,trim($input['email']),$redirect);
            apiResponse(200,['success'=>true,'request_id'=>$request,'expires_in'=>300]);
        }
        $handoff = ssoHandoffRequest($input);
        if (!is_string($input['request_id'] ?? null) || !is_string($input['proof'] ?? null)) apiError(400,'درخواست نامعتبر است.');
        $res = verifySsoEmail($pdo,$service,$input['request_id'],$input['proof'],$input['otp'] ?? null);
        finishIdentityRequest($pdo,$res,$handoff,$service,'login');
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
            coreIncident($pdo,'auth.exchange',$e);
            apiError(503, 'تبادل کد ورود موقتاً در دسترس نیست.');
        }
        ssoEvent($pdo, $client['id'], 'exchange', $result ? 'ok' : 'invalid_code');
        if (!$result) {
            apiError(400, 'کد ورود نامعتبر، مصرف‌شده یا منقضی است.');
        }
        coreClientSeen($pdo,$client['id']);
        apiResponse(200, ['success' => true, 'token_data' => $result]);

    case 'login':
        $handoff = ssoHandoffRequest($input);
        $identifier = $input['identifier'] ?? $input['username'] ?? '';
        $password = $input['password'] ?? '';
        if (!is_string($identifier) || !is_string($password)) {
            apiError(400, 'اطلاعات ورود نامعتبر است.');
        }
        $identifier = trim($identifier);
        $res = attemptClientLogin($pdo, $identifier, $password, true, $input['otp'] ?? '', $service);
        finishIdentityRequest($pdo, $res, $handoff, $service, 'login');
    case 'register':
        if (!empty($service['require_mfa'])) apiError(403,'این سرویس فقط حساب دارای ورود دومرحله‌ای می‌پذیرد.');
        $handoff = ssoHandoffRequest($input);
        $res = attemptClientRegister($pdo, $input, true, null, false, $service);
        finishIdentityRequest($pdo, $res, $handoff, $service, 'register');

    case 'profile':
    case 'verify_token':
        if (empty($token)) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن احراز هویت در درخواست یافت نشد.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare("
            SELECT t.*, u.id as user_id, u.uuid, u.username, u.display_name, u.phone, u.email, u.is_verified, u.status, COALESCE(w.balance_irr - w.locked_balance_irr, 0) as balance_irr
            FROM user_tokens t
            JOIN users u ON t.user_id = u.id
            LEFT JOIN wallets w ON u.id = w.user_id
            WHERE t.token = ? AND t.expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([coreTokenDigest($token)]);
        $tokData = $stmt->fetch();

        if (!$tokData || $tokData['status'] !== 'active') {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'توکن نامعتبر یا منقضی شده است.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // اطمینان از وجود کیف پول در دیتابیس
        $userId = (int)$tokData['user_id'];
        $userBalance = (int)$tokData['balance_irr'];

        $client = null;
        $access = null;
        if ($tokData['token_type'] === 'identity') {
            $access = ssoAccess($pdo, (int)$tokData['id']);
            $client = integrationClients()[$access['client_id'] ?? ''] ?? null;
            if ($access && in_array('openid',explode(',',$access['scopes']),true)) apiError(401,'از مسیر UserInfo استفاده کنید.');
            if (empty($client['managed']) || !$client['enabled']) apiError(401, 'سرویس غیرفعال است.');
        }
        $transactions = [];
        if (!$client && $action === 'profile') {
            $history = $pdo->prepare('SELECT t.amount, t.balance_after, t.type, t.service_source, t.reference_id, t.created_at
                FROM wallet_transactions t JOIN wallets w ON w.id = t.wallet_id
                WHERE w.user_id = ? ORDER BY t.id DESC LIMIT 50');
            $history->execute([$userId]);
            $transactions = $history->fetchAll();
        }

        // به‌روزرسانی زمان آخرین استفاده از توکن
        $pdo->prepare("UPDATE user_tokens SET last_used_at = NOW() WHERE id = ?")->execute([$tokData['id']]);

        apiResponse(200, [
            'success' => true,
            'user'    => ssoClaims([
                'id'           => $userId,
                'uuid'         => $tokData['uuid'],
                'username'     => $tokData['username'],
                'display_name' => ($tokData['display_name'] ?? '') === '' ? $tokData['username'] : $tokData['display_name'],
                'phone'        => $tokData['phone'],
                'email'        => $tokData['email'],
                'is_verified'  => (bool)$tokData['is_verified'],
                'balance_irr'  => $userBalance
            ], $client, $access['scopes'] ?? null),
            'client_id' => $access['client_id'] ?? null,
            'expires_at' => $tokData['expires_at']
        ] + ($action === 'profile' ? ['transactions' => $transactions] : []));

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
        if ($displayName === '') {
            $displayName = ($currUser['display_name'] ?? '') === '' ? $currUser['username'] : $currUser['display_name'];
        }

        $emailInput = trim($input['email'] ?? '');
        $phoneInput = corePhone($input['phone'] ?? '');

        if (mb_strlen($displayName) > 100
            || ($emailInput !== '' && !filter_var($emailInput, FILTER_VALIDATE_EMAIL))
            || ($phoneInput !== '' && !preg_match('/^09[0-9]{9}$/D', $phoneInput))) {
            apiError(400, 'فرمت نام، ایمیل یا شماره موبایل نامعتبر است.');
        }

        if (($phoneInput !== '' && $phoneInput !== $currUser['phone'])
            || ($emailInput !== '' && $emailInput !== $currUser['email'])) {
            apiError(409, 'برای تغییر شماره یا ایمیل، از بخش امنیت حساب ونوکس استفاده کنید.');
        }

        $pdo->beginTransaction();
        $upStmt = $pdo->prepare("UPDATE users SET display_name = ?, updated_at = NOW()
            WHERE users.id = ? AND users.status = 'active' AND EXISTS (
                SELECT 1 FROM user_tokens t WHERE t.user_id = users.id AND t.token = ? AND t.expires_at > NOW()
            )");
        $upStmt->execute([$displayName, $userId, coreTokenDigest($token)]);
        if ($upStmt->rowCount() === 0 && activeCoreUserId($pdo, $token) === null) {
            $pdo->rollBack();
            apiError(401, 'نشست کاربر دیگر معتبر نیست.');
        }

        queueSsoEvent($pdo,$userId,'user.updated');
        // ثبت لاگ ویرایش پروفایل در تاریخچه امنیتی کاربر
        logUserActivity($pdo, $userId, 'profile_updated', 'success', "اطلاعات پروفایل کاربر به‌روزرسانی گردید (نام نمایشی: {$displayName})");

        // دریافت اطلاعات تازه و موجودی کیف پول
        $userRow = $pdo->prepare("SELECT u.*, COALESCE(w.balance_irr - w.locked_balance_irr, 0) as balance_irr FROM users u LEFT JOIN wallets w ON u.id = w.user_id WHERE u.id = ?");
        $userRow->execute([$userId]);
        $u = $userRow->fetch();

        $pdo->commit();
        apiResponse(200, [
            'success' => true,
            'message' => 'مشخصات شما با موفقیت در هسته مرکزی به‌روزرسانی شد.',
            'user'    => [
                'id'           => (int)$u['id'],
                'uuid'         => $u['uuid'],
                'username'     => $u['username'],
                'display_name' => $u['display_name'],
                'phone'        => $u['phone'],
                'email'        => $u['email'],
                'is_verified'  => (bool)$u['is_verified'],
                'balance_irr'  => (int)$u['balance_irr']
            ]
        ]);

    case 'logout':
        if (!preg_match('/^[a-f0-9]{64}$/iD', $token)) {
            apiError(401, 'برای خروج، توکن احراز هویت را ارسال کنید.');
        }
        try {
            $revoked = logoutCoreAccount($pdo, coreTokenDigest($token));
        } catch (Throwable $e) {
            coreIncident($pdo, 'auth.logout', $e);
            apiError(503, 'خروج موقتاً در دسترس نیست. دوباره تلاش کنید.');
        }
        apiResponse(200, ['success' => true, 'scope' => 'global', 'revoked' => $revoked]);

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'عملیات احراز هویت نامعتبر است.'], JSON_UNESCAPED_UNICODE);
        break;
}
