<?php
/**
 * Venux Core - Client Authentication & Deep Activity Tracking
 * احراز هویت کاربران اکوسیستم، استخراج جامع اطلاعات کلاینت و صدور توکن متمرکز Core
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/integrations.php';
require_once __DIR__ . '/sso.php';
require_once __DIR__ . '/browser_sessions.php';
require_once __DIR__ . '/auth_limits.php';
require_once __DIR__ . '/identity.php';

/**
 * استخراج دقیق و جامع تمام اطلاعات کلاینت، مرورگر، سیستم‌عامل و دیوایس کاربر
 */
function getClientDetailedMetadata(): array
{
    $ip = coreClientIp();
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown User-Agent';

    // ۲. شناسایی سیستم‌عامل (OS)
    $os = 'Unknown OS';
    $osPatterns = [
        '/windows nt 10/i'      => 'Windows 10/11',
        '/windows nt 6.3/i'     => 'Windows 8.1',
        '/windows nt 6.2/i'     => 'Windows 8',
        '/windows nt 6.1/i'     => 'Windows 7',
        '/android/i'            => 'Android',
        '/iphone/i'             => 'iOS (iPhone)',
        '/ipad/i'               => 'iPadOS',
        '/macintosh|mac os x/i' => 'macOS',
        '/cros/i'               => 'ChromeOS',
        '/ubuntu/i'             => 'Ubuntu Linux',
        '/linux/i'              => 'Linux'
    ];
    foreach ($osPatterns as $pattern => $name) {
        if (preg_match($pattern, $userAgent)) {
            $os = $name;
            break;
        }
    }

    // ۳. شناسایی مرورگر (Browser)
    $browser = 'Unknown Browser';
    if (preg_match('/edg(?:e|a|ios)?\//i', $userAgent)) {
        $browser = 'Microsoft Edge';
    } elseif (preg_match('/opera|opr\//i', $userAgent)) {
        $browser = 'Opera';
    } elseif (preg_match('/chrome|crios/i', $userAgent)) {
        $browser = 'Google Chrome';
    } elseif (preg_match('/firefox|fxios/i', $userAgent)) {
        $browser = 'Mozilla Firefox';
    } elseif (preg_match('/safari/i', $userAgent) && !preg_match('/chrome/i', $userAgent)) {
        $browser = 'Apple Safari';
    }

    // ۴. نوع دستگاه (Device Type)
    $deviceType = 'Desktop';
    if (preg_match('/tablet|ipad/i', $userAgent) || ($os === 'Android' && !preg_match('/mobile/i', $userAgent))) {
        $deviceType = 'Tablet';
    } elseif (preg_match('/mobile|android|iphone/i', $userAgent)) {
        $deviceType = 'Mobile';
    }

    return [
        'ip'          => $ip,
        'user_agent'  => $userAgent,
        'os'          => $os,
        'browser'     => $browser,
        'device_type' => $deviceType,
        'accept_lang' => $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '—'
    ];
}

/**
 * ثبت لاگ دقیق فعالیت امنیتی کاربر در جدول user_activity_logs
 */
function logUserActivity(PDO $pdo, int $userId, string $action, string $status = 'success', string $details = ''): void
{
    try {
        $meta = getClientDetailedMetadata();
        $stmt = $pdo->prepare("
            INSERT INTO user_activity_logs 
            (user_id, action, ip_address, user_agent, os, browser, device_type, status, details, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $userId,
            $action,
            $meta['ip'],
            $meta['user_agent'],
            $meta['os'],
            $meta['browser'],
            $meta['device_type'],
            $status,
            $details
        ]);
    } catch (Exception $e) {
        error_log("Failed to log user activity: " . $e->getMessage());
    }
}

/**
 * صدور توکن امن یکپارچه هسته مرکزی (Venux Core Token)
 */
function generateUserCoreToken(PDO $pdo, int $userId, int $daysValid = 30, ?array $client = null): array
{
    $token = bin2hex(random_bytes(32)); // ۶۴ کاراکتر هگزادسیمال امن
    $daysValid = $client['lifetime_days'] ?? $daysValid;
    $expiry = $pdo->prepare('SELECT DATE_ADD(NOW(), INTERVAL ? DAY)');
    $expiry->execute([$daysValid]);
    $expiresAt = $expiry->fetchColumn();
    $meta = getClientDetailedMetadata();

    $stmt = $pdo->prepare("
        INSERT INTO user_tokens (user_id, token, token_type, expires_at, created_ip, created_at)
        VALUES (?, ?, ?, ?, ?, NOW())
    ");
    $stmt->execute([$userId, coreTokenDigest($token), empty($client['managed']) ? 'bearer' : 'identity', $expiresAt, $meta['ip']]);
    if ($client !== null) {
        $pdo->prepare('INSERT INTO sso_access(token_id,client_id,scopes) VALUES (?,?,?)')
            ->execute([$pdo->lastInsertId(), $client['id'], $client['scopes'] ?? '']);
    }

    if (!empty($client['managed'])) {
        queueSsoEvent($pdo,$userId,'auth.login',$client['id']);
    }

    // ثبت لاگ صدور توکن
    logUserActivity($pdo, $userId, 'token_issued', 'success', "توکن احراز هویت با اعتبار {$daysValid} روزه صادر گردید.");

    return [
        'token'      => $token,
        'token_type' => 'bearer',
        'expires_at' => $expiresAt
    ];
}

/**
 * لاگین کاربر و صدور توکن
 */
function coreBearerToken(): string
{
    $header = coreAuthorizationHeader();
    return preg_match('/^Bearer ([a-f0-9]{64})$/iD', $header, $match) ? $match[1] : '';
}

function logoutCoreAccount(PDO $pdo, string $digest, bool $browser = false): bool
{
    $source = $browser ? 'user_browser_sessions WHERE session_hash' : 'user_tokens WHERE token';
    $query = "SELECT user_id FROM $source = ? AND expires_at > NOW()";
    $lookup = $pdo->prepare($query);
    $lookup->execute([$digest]);
    $id = $lookup->fetchColumn();
    if (!$id) {
        return false;
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$id]);
        $check = $pdo->prepare($query . ' FOR UPDATE');
        $check->execute([$digest]);
        if ((int)$check->fetchColumn() !== (int)$id) {
            return false;
        }
        revokeCoreUserTokens($pdo, (int)$id);
        logUserActivity($pdo, (int)$id, 'logout', 'success', 'خروج از همهٔ سایت‌ها و دستگاه‌ها');
        ssoEvent($pdo, '', 'logout', 'ok', (int)$id);
        $pdo->commit();
        return true;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function revokeCoreUserTokens(PDO $pdo, int $userId): void
{
    $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
    queueSsoEvent($pdo, $userId, 'session.revoked_all');
    $pdo->prepare('DELETE FROM user_browser_sessions WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('DELETE FROM sso_sms_login WHERE user_id=?')->execute([$userId]);
    $pdo->prepare('DELETE FROM sso_email_login WHERE user_id=?')->execute([$userId]);
    $pdo->prepare('DELETE FROM sso_codes WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('DELETE FROM user_tokens WHERE user_id = ?')->execute([$userId]);
}

function invalidateCorePasswordResets(PDO $pdo, int $userId): void
{
    $pdo->prepare("UPDATE password_reset_requests SET status = 'expired', otp_code = '', reset_token = NULL
        WHERE user_id = ? AND status IN ('pending', 'verified')")->execute([$userId]);
}

function coreTokenDigest(string $token): string
{
    return 'sha256:' . hash('sha256', $token);
}

function activeCoreUserId(PDO $pdo, string $token): ?int
{
    if (!preg_match('/^[a-f0-9]{64}$/iD', $token)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT u.id FROM user_tokens t JOIN users u ON u.id = t.user_id
        WHERE t.token_type = 'bearer' AND t.token = ? AND t.expires_at > NOW() AND u.status = 'active' LIMIT 1");
    $stmt->execute([coreTokenDigest($token)]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

function findUserByLoginIdentifier(PDO $pdo, string $identifier): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? OR phone IN (?, ?) OR email = ? LIMIT 2');
    $phone = corePhone($identifier);
    $stmt->execute([$identifier, $identifier, preg_match('/^09[0-9]{9}$/D', $phone) ? $phone : $identifier, $identifier]);
    $users = $stmt->fetchAll();
    return count($users) === 1 ? $users[0] : null;
}

function attemptClientLogin(PDO $pdo, string $identifier, string $password, bool $issueToken = true, mixed $otp = null, ?array $client = null): array
{
    $identifier = trim($identifier);
    if (empty($identifier) || empty($password)) {
        return ['success' => false, 'message' => 'نام کاربری/شماره/ایمیل و رمز عبور الزامی است.'];
    }

    $ip = getClientDetailedMetadata()['ip'];
    $failure = ['success' => false, 'message' => 'اطلاعات ورود نامعتبر است یا ورود موقتاً محدود شده است.'];
    $user = findUserByLoginIdentifier($pdo, $identifier);
    $identity = $user ? (string)$user['id'] : mb_strtolower($identifier);
    if (!reserveCoreAttempt($pdo, 'client-ip', $ip, 40, 600)
        || !reserveCoreAttempt($pdo, 'client-login', $identity, 8, 600)) {
        ssoEvent($pdo,$client['id'] ?? '', 'login.limit','limited',$user['id'] ?? null);
        return $failure;
    }

    $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    $valid = password_verify($password, $hash);
    if (!$user || !$valid || $user['status'] !== 'active') {
        if ($user) {
            logUserActivity($pdo, (int)$user['id'], 'login', 'failed', 'اطلاعات ورود پذیرفته نشد.');
        }
        return $failure;
    }

    $userId = (int)$user['id'];
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $account = $pdo->prepare("SELECT * FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $account->execute([$userId]);
        $user = $account->fetch();
        if (!$user || !hash_equals($hash, $user['password_hash'])) {
            return $failure;
        }
        $factor = coreUserFactor($pdo,$userId);
        if (!$factor && !empty($client['require_mfa'])) {
            return ['success'=>false,'error_code'=>'MFA_SETUP_REQUIRED','message'=>'ابتدا ورود دومرحله‌ای حساب را فعال کنید.'];
        }
        if ($factor && !coreAcceptFactor($pdo,$userId,$factor,$otp)) {
            return ['success'=>false,'error_code'=>'OTP_REQUIRED','message'=>'کد تازهٔ برنامهٔ ورود دومرحله‌ای را وارد کنید.'];
        }
        clearCoreAttempts($pdo, 'client-login', $identity);
        logUserActivity($pdo, $userId, 'login', 'success', 'ورود موفقیت‌آمیز به سامانه یکپارچه ونوکس');
        $tokenData = $issueToken ? generateUserCoreToken($pdo, $userId, 30, $client) : null;
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } finally {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    return [
        'success'    => true,
        'message'    => 'ورود با موفقیت انجام شد.',
        'user'       => [
            'id'           => $user['id'],
            'uuid'         => $user['uuid'],
            'username'     => $user['username'],
            'display_name' => $user['display_name'],
            'phone'        => $user['phone'],
            'email'        => $user['email'],
            'is_verified'  => (bool)$user['is_verified']
        ],
        'token_data' => $tokenData
    ];
}

/**
 * ثبت‌نام کاربر جدید و صدور آنی توکن
 */
function attemptClientRegister(PDO $pdo, array $data, bool $issueToken = true, ?array $sso = null, bool $rememberBrowser = false, ?array $client = null): array
{
    foreach (['username', 'phone', 'email', 'display_name'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            return ['success' => false, 'message' => 'فرمت اطلاعات ثبت‌نام نامعتبر است.'];
        }
    }
    $username    = trim($data['username'] ?? '');
    $password    = $data['password'] ?? '';
    $phone       = corePhone($data['phone'] ?? '') ?: null;
    $email       = trim($data['email'] ?? '') ?: null;
    $displayName = trim($data['display_name'] ?? '') ?: $username;

    if (empty($username) || empty($password)) {
        return ['success' => false, 'message' => 'نام کاربری و رمز عبور الزامی هستند.'];
    }

    if (!coreValidPassword($password)) {
        return ['success' => false, 'message' => 'رمز عبور باید حداقل ۶ نویسه و حداکثر ۷۲ بایت باشد.'];
    }

    if (empty($phone) && empty($email)) {
        return ['success' => false, 'message' => 'حداقل وارد کردن شماره موبایل یا آدرس ایمیل الزامی است.'];
    }
    if (mb_strlen($username) > 50 || mb_strlen($displayName) > 100 || ($phone !== null && !preg_match('/^09[0-9]{9}$/D', $phone))
        || ($email !== null && (strlen($email) > 191 || !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
        return ['success' => false, 'message' => 'طول یا فرمت اطلاعات ثبت‌نام نامعتبر است.'];
    }

    // بررسی یکتایی نام کاربری
    $chk = $pdo->prepare("SELECT id FROM users WHERE username = ?");
    $chk->execute([$username]);
    if ($chk->fetch()) {
        return ['success' => false, 'message' => 'این نام کاربری قبلاً ثبت شده است.'];
    }

    if ($phone) {
        $chkPhone = $pdo->prepare("SELECT id FROM users WHERE phone = ?");
        $chkPhone->execute([$phone]);
        if ($chkPhone->fetch()) {
            return ['success' => false, 'message' => 'این شماره موبایل قبلاً ثبت شده است.'];
        }
    }

    if ($email) {
        $chkEmail = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $chkEmail->execute([$email]);
        if ($chkEmail->fetch()) {
            return ['success' => false, 'message' => 'این ایمیل قبلاً ثبت شده است.'];
        }
    }

    $uuid = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
    );
    $passHash = password_hash($password, PASSWORD_BCRYPT);

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO users (uuid, username, phone, email, password_hash, display_name, status, is_verified, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())
        ");
        $stmt->execute([$uuid, $username, $phone, $email, $passHash, $displayName]);
        $newUserId = (int)$pdo->lastInsertId();

        // ایجاد کیف پول کاربر با بالانس صفر
        $pdo->prepare("INSERT INTO wallets (user_id, balance_irr, created_at) VALUES (?, 0, NOW())")->execute([$newUserId]);

        $tokenData = null;
        $ssoCode = null;
        if ($sso !== null) {
            $ssoCode = createSsoCode($pdo, $newUserId, $sso['redirect_uri'], $sso['client_id'], $sso['code_challenge'] ?? '');
        } elseif ($issueToken) {
            $tokenData = generateUserCoreToken($pdo, $newUserId, 30, $client);
            if (!empty($client['managed'])) queueSsoEvent($pdo,$newUserId,'user.created',$client['id']);
        }
        $browserToken = $rememberBrowser ? createCoreBrowserSession($pdo, $newUserId) : null;
        $pdo->commit();
        if ($browserToken !== null) {
            setCoreBrowserSessionCookie($browserToken);
        }

        // ثبت لاگ ثبت‌نام همراه با استخراج تمام مشخصات کلاینت
        logUserActivity($pdo, $newUserId, 'register', 'success', 'ثبت‌نام حساب کاربری جدید در اکوسیستم ونوکس');

        $result = [
            'success'    => true,
            'message'    => $tokenData === null ? 'ثبت‌نام با موفقیت انجام شد.' : 'ثبت‌نام با موفقیت انجام شد و توکن دسترسی صادر گردید.',
            'user'       => [
                'id'           => $newUserId,
                'uuid'         => $uuid,
                'username'     => $username,
                'display_name' => $displayName,
                'phone'        => $phone,
                'email'        => $email,
                'is_verified'  => false
            ],
            'token_data' => $tokenData
        ];
        if ($ssoCode !== null) {
            $result['sso_code'] = $ssoCode;
        }
        return $result;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Client registration: ' . $e->getMessage());
        return ['success' => false, 'message' => 'ثبت‌نام انجام نشد.'];
    }
}

/**
 * اعتبارسنجی امن آدرس هدایت (Open Redirect Protection)
 */
