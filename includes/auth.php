<?php
/**
 * Venux Core - Authentication Service & Session Manager
 * احراز هویت و مدیریت نشست‌های امن پنل مدیریت ونوکس
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth_limits.php';
require_once __DIR__ . '/admin_totp.php';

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
function attemptAdminLogin(string $usernameOrEmail, string $password, string $otp = ''): array
{
    startSecureSession();
    $usernameOrEmail = trim($usernameOrEmail);
    $failure = ['success' => false, 'message' => 'اطلاعات ورود نامعتبر است یا ورود موقتاً محدود شده است.'];
    if ($usernameOrEmail === '' || $password === '') {
        return $failure;
    }

    try {
        $pdo = getDBConnection();
        $ip = getClientIp();
        $stmt = $pdo->prepare('SELECT * FROM admins WHERE username = ? OR email = ? LIMIT 2');
        $stmt->execute([$usernameOrEmail, $usernameOrEmail]);
        $matches = $stmt->fetchAll();
        $admin = count($matches) === 1 ? $matches[0] : null;
        $identity = $admin ? (string)$admin['id'] : mb_strtolower($usernameOrEmail);
        if (!reserveCoreAttempt($pdo, 'admin-ip', $ip, 30, 600)
            || !reserveCoreAttempt($pdo, 'admin-login', $identity, 8, 600)) {
            return $failure;
        }

        $hash = $admin['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $valid = password_verify($password, $hash);
        if (!$admin || $admin['status'] !== 'active' || !$valid || $password === 'admin123') {
            return $failure;
        }

        $factor = coreAdminFactor($pdo, (int)$admin['id']);
        if ($factor && !consumeCoreAdminOtp($pdo, (int)$admin['id'], $factor, $otp)) {
            return ['success' => false, 'message' => 'کد یک‌بارمصرف برنامهٔ احراز هویت را وارد کنید.'];
        }
        clearCoreAttempts($pdo, 'admin-login', $identity);
        $pdo->prepare('UPDATE admins SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?')
            ->execute([$ip, $admin['id']]);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        $_SESSION['admin_password_proof'] = hash('sha256', $hash);

        return ['success' => true, 'message' => 'ورود موفقیت‌آمیز بود.'];
    } catch (Throwable $e) {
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
    return coreClientIp();
}
