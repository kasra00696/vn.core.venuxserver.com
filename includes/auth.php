<?php
/**
 * Venux Core - Authentication Service & Session Manager
 * احراز هویت و مدیریت نشست‌های امن پنل مدیریت ونوکس
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../config/database.php';

/**
 * راه‌اندازی نشست امن با فلگ‌های حفاظتی
 */
function startSecureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
            (!empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
            (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        );

        session_set_cookie_params([
            'lifetime' => 86400 * 3, // ۳ روز
            'path'     => '/',
            'domain'   => '',        // کوکی روی دامنه جاری
            'secure'   => $isHttps,
            'httponly' => true,      // عدم دسترسی جاوااسکریپت به کوکی نشست
            'samesite' => 'Lax'      // محافظت در برابر حملات CSRF
        ]);

        session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1]);
    }
}

/**
 * تولید توکن امن CSRF
 */
function generateCsrfToken(): string
{
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * اعتبارسنجی توکن CSRF
 */
function verifyCsrfToken(mixed $token): bool
{
    startSecureSession();
    if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * بررسی وضعیت لاگین بودن ادمین
 */
function isAdminLoggedIn(): bool
{
    return getCurrentAdmin() !== null;
}

/**
 * الزام ورود ادمین (در صورت لاگین نبودن به صفحه ورود هدایت می‌شود)
 */
function requireAdminAuth(string $redirectUrl = '../login.php'): void
{
    if (!isAdminLoggedIn()) {
        header("Location: " . $redirectUrl);
        exit;
    }
}

/**
 * دریافت اطلاعات مدیر جاری لاگین‌شده
 */
function getCurrentAdmin(): ?array
{
    startSecureSession();
    $id = (int)($_SESSION['admin_id'] ?? 0);
    $proof = $_SESSION['admin_password_proof'] ?? '';
    if ($id <= 0 || !is_string($proof) || $proof === '') {
        return null;
    }

    static $cache = [];
    if (!array_key_exists($id, $cache)) {
        $stmt = getDBConnection()->prepare('SELECT id, username, display_name, role, email, permissions, status, password_hash
            FROM admins WHERE id = ?');
        $stmt->execute([$id]);
        $cache[$id] = $stmt->fetch() ?: null;
    }
    $admin = $cache[$id];
    if (!$admin || $admin['status'] !== 'active' || !hash_equals(hash('sha256', $admin['password_hash']), $proof)) {
        unset($_SESSION['admin_id'], $_SESSION['admin_password_proof']);
        return null;
    }
    unset($admin['password_hash'], $admin['status']);
    return $admin;
}

/**

 * تلاش برای احراز هویت ادمین
 *
 * @param string $usernameOrEmail نام کاربری یا ایمیل
 * @param string $password رمز عبور
 * @return array ['success' => bool, 'message' => string]
 */
function attemptAdminLogin(string $usernameOrEmail, string $password): array
{
    startSecureSession();
    $usernameOrEmail = trim($usernameOrEmail);

    if (empty($usernameOrEmail) || empty($password)) {
        return ['success' => false, 'message' => 'لطفاً نام کاربری و رمز عبور را وارد کنید.'];
    }

    // کنترل تلاش‌های ناموفق لاگین ادمین (Brute Force Protection: حداکثر ۵ تلاش در ۵ دقیقه)
    $now = time();
    $lockoutTime = $_SESSION['admin_login_lockout'] ?? 0;
    if ($now < $lockoutTime) {
        $remainingSec = $lockoutTime - $now;
        $remMinutes = ceil($remainingSec / 60);
        return [
            'success' => false,
            'message' => "تعداد تلاش‌های ناموفق بیش از حد مجاز بوده است. لطفاً {$remMinutes} دقیقه دیگر مجدداً تلاش فرمایید."
        ];
    }
    if ($lockoutTime > 0) {
        unset($_SESSION['admin_login_attempts'], $_SESSION['admin_login_lockout']);
    }

    try {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare("SELECT * FROM admins WHERE username = :u1 OR email = :u2 LIMIT 1");
        $stmt->execute([
            ':u1' => $usernameOrEmail,
            ':u2' => $usernameOrEmail
        ]);
        $admin = $stmt->fetch();

        if (!$admin) {
            $_SESSION['admin_login_attempts'] = ($_SESSION['admin_login_attempts'] ?? 0) + 1;
            if ($_SESSION['admin_login_attempts'] >= 5) {
                $_SESSION['admin_login_lockout'] = $now + 300;
            }
            return ['success' => false, 'message' => 'اطلاعات ورود نامعتبر است.'];
        }

        if ($admin['status'] !== 'active') {
            return ['success' => false, 'message' => 'حساب کاربری شما معلق یا غیرفعال است. با مدیر ارشد تماس بگیرید.'];
        }

        $isPasswordCorrect = $password !== 'admin123' && password_verify($password, $admin['password_hash']);

        if (!$isPasswordCorrect) {
            $_SESSION['admin_login_attempts'] = ($_SESSION['admin_login_attempts'] ?? 0) + 1;
            if ($_SESSION['admin_login_attempts'] >= 5) {
                $_SESSION['admin_login_lockout'] = $now + 300;
            }
            return ['success' => false, 'message' => 'رمز عبور وارد شده نادرست است.'];
        }

        // ورود موفق: ریست کردن شمارنده تلاش‌های ناموفق
        unset($_SESSION['admin_login_attempts'], $_SESSION['admin_login_lockout']);

        // لاگین موفق: نوسازی شناسه نشست جهت جلوگیری از Session Fixation
        session_regenerate_id(true);

        $_SESSION['admin_id']          = (int)$admin['id'];
        $_SESSION['admin_password_proof'] = hash('sha256', $admin['password_hash']);

        // ثبت آخرین آی‌پی و زمان ورود
        $clientIp = getClientIp();
        $updateStmt = $pdo->prepare("UPDATE admins SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id");
        $updateStmt->execute([':ip' => $clientIp, ':id' => $admin['id']]);

        return ['success' => true, 'message' => 'ورود موفقیت‌آمیز بود.'];

    } catch (PDOException $e) {
        unset($_SESSION['admin_id'], $_SESSION['admin_password_proof']);
        error_log('Admin login: ' . $e->getMessage());
        return ['success' => false, 'message' => 'ورود موقتاً در دسترس نیست.'];
    }
}

/**
 * بررسی اینکه آیا ادمین جاری پرمیشن مشخصی را دارد یا خیر
 */
function hasAdminPermission(string $permission): bool
{
    $admin = getCurrentAdmin();
    if (!$admin) {
        return false;
    }
    if ($admin['role'] === 'super_admin') {
        return true;
    }

    $permissions = json_decode($admin['permissions'] ?? '[]', true);
    return is_array($permissions) && in_array($permission, $permissions, true);
}

/**

 * الزام داشتن یک پرمیشن، در غیر این صورت ری‌دایرکت با پیام خطا
 */
function requireAdminPermission(string $permission, string $redirectUrl = 'index.php'): void
{
    requireAdminAuth('../login.php');

    if (!hasAdminPermission($permission)) {
        header("Location: " . $redirectUrl . "?err=access_denied");
        exit;
    }
}

/**
 * دریافت لیست تمام پرمیشن‌های قابل تخصیص در سیستم
 */
function getAllAvailablePermissions(): array
{
    return [
        'users.view'      => ['title' => 'مشاهده لیست و اطلاعات کاربران', 'group' => 'کاربران'],
        'users.manage'    => ['title' => 'ویرایش، مسدودسازی و مدیریت کاربران', 'group' => 'کاربران'],
        'finance.view'    => ['title' => 'مشاهده تراکنش‌ها و موجودی کیف پول‌ها', 'group' => 'مالی'],
        'finance.manage'  => ['title' => 'شارژ و کسر دستی موجودی کیف پول کاربر', 'group' => 'مالی'],
        'sms.view'        => ['title' => 'مشاهده وضعیت و تاریخچه پیامک‌ها', 'group' => 'پیامک و اطلاع‌رسانی'],
        'sms.send'        => ['title' => 'ارسال پیامک و مدیریت تنظیمات وب‌سرویس', 'group' => 'پیامک و اطلاع‌رسانی'],
        'admins.view'     => ['title' => 'مشاهده لیست مدیران سیستم', 'group' => 'مدیران'],
        'admins.manage'   => ['title' => 'افزودن، ویرایش، حذف و تخصیص پرمیشن مدیران', 'group' => 'مدیران'],
        'settings.manage' => ['title' => 'مدیریت تنظیمات سامانه و ماژول‌ها', 'group' => 'تنظیمات']
    ];
}

/**
 * دریافت پرمیشن‌های پیش‌فرض هر نقش (RBAC)
 */
function getRoleDefaultPermissions(string $role): array
{
    switch ($role) {
        case 'super_admin':
            return ['*'];
        case 'finance_manager':
            return ['finance.view', 'finance.manage', 'users.view', 'sms.view'];
        case 'support_agent':
            return ['users.view', 'finance.view', 'sms.view'];
        case 'server_operator':
            return ['users.view'];
        default:
            return [];
    }
}

/**
 * خروج امن از پنل ادمین
 */
function adminLogout(): void
{
    startSecureSession();
    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    session_destroy();
}

/**
 * دریافت آی‌پی کلاینت (سازگار با کلودفلر و پروکسی‌های cPanel)
 */
function getClientIp(): string
{
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    
    // فقط در صورتی هدرهای پراکسی بررسی می‌شوند که درخواست از کلودفلر یا لوکال‌هاست/ریورس‌پروکسی باشد
    $trustedProxies = ['127.0.0.1', '::1'];
    $isFromProxy = in_array($remoteAddr, $trustedProxies, true) || 
                   (!empty($_SERVER['HTTP_CF_RAY']) && !empty($_SERVER['HTTP_CF_CONNECTING_IP']));

    if ($isFromProxy) {
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
            return trim($_SERVER['HTTP_CF_CONNECTING_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ipList = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $clientIp = trim($ipList[0]);
            if (filter_var($clientIp, FILTER_VALIDATE_IP)) {
                return $clientIp;
            }
        }
    }

    return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '127.0.0.1';
}
