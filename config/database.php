<?php
/**
 * Venux Core database configuration and connection.
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

// ۱. بارگذاری مشخصات ذخیره‌شده از ویزارد وب (در صورت وجود)
$credentialsFile = __DIR__ . '/database_credentials.php';
if (file_exists($credentialsFile)) {
    require_once $credentialsFile;
}

// ۲. تعریف پیش‌فرض‌ها در صورتی که توسط ویزارد یا فایل ست نشده باشند
if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ?: '3306');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: '');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: '');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

/**
 * بررسی اینکه آیا سامانه قبلاً پیکربندی و قفل شده است یا خیر
 */
function isSystemLocked(): bool
{
    return file_exists(__DIR__ . '/installed.lock');
}

/**
 * باز کردن اتصال PDO به دیتابیس ونوکس.
 */
function connectCoreDatabase(string $host, string $port, string $name, string $user, string $password): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, DB_CHARSET);
    return new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function getDBConnection(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    try {
        if (DB_NAME === '' || DB_USER === '') {
            throw new RuntimeException('Database credentials are missing.');
        }
        $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, DB_NAME, DB_USER, DB_PASS);
        return $pdo;
    } catch (Throwable $e) {
        error_log('Core database connection: ' . $e->getMessage());
        http_response_code(503);
        if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'پایگاه داده در دسترس نیست.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!isSystemLocked() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && DB_NAME === '') {
            header('Location: /setup.php', true, 303);
            exit;
        }
        showDatabaseErrorScreen('اتصال به پایگاه داده برقرار نشد.');
        exit;
    }
}

/**
 * دریافت مقدار یک تنظیم از جدول system_settings
 */

function getSystemSetting(PDO $pdo, string $key, string $default = ''): string
{
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (string)$val : $default;
    } catch (Exception $e) {
        return $default;
    }
}

/**
 * ذخیره یک گروه از تنظیمات در یک تراکنش
 */
function saveSystemSettings(PDO $pdo, array $settings): bool
{
    $started = false;
    try {
        $pdo->beginTransaction();
        $started = true;
        $stmt = $pdo->prepare("
            INSERT INTO system_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        foreach ($settings as $key => $value) {
            $stmt->execute([$key, $value]);
        }
        return $pdo->commit();
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('System settings save failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * نمایش صفحه راهنمای اتصال دیتابیس در سی‌پنل به همراه دکمه ورود به ویزارد نصب
 */
function showDatabaseErrorScreen(string $errorMessage): void
{
    http_response_code(503);
    $isLocked = isSystemLocked();
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>خطا در اتصال به پایگاه داده | Venux Core</title>
        <style>
            * { box-sizing: border-box; margin: 0; padding: 0; font-family: Tahoma, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
            body { background: #0c0d14; color: #e2e8f0; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; }
            .card { background: #151726; border: 1px solid #282b45; border-radius: 16px; max-width: 620px; width: 100%; padding: 36px 30px; box-shadow: 0 20px 45px rgba(0,0,0,0.45); }
            .badge { display: inline-block; padding: 6px 14px; border-radius: 999px; background: rgba(239, 68, 68, 0.15); color: #f87171; font-size: 13px; font-weight: bold; margin-bottom: 18px; }
            h1 { font-size: 22px; color: #fff; margin-bottom: 14px; line-height: 1.5; }
            p { font-size: 14px; color: #94a3b8; line-height: 1.8; margin-bottom: 16px; }
            .code-box { background: #0b0c13; border: 1px solid #23263b; border-radius: 10px; padding: 14px 16px; font-family: monospace; font-size: 12px; color: #fca5a5; word-break: break-all; margin-bottom: 22px; direction: ltr; text-align: left; }
            .btn-setup { display: inline-flex; align-items: center; justify-content: center; width: 100%; background: #675cda; color: #fff; text-decoration: none; padding: 14px 20px; border-radius: 12px; font-weight: bold; font-size: 14px; margin-top: 10px; transition: background 0.2s; }
            .btn-setup:hover { background: #7b71e8; }
            .footer { font-size: 12px; color: #64748b; text-align: center; margin-top: 20px; }
        </style>
    </head>
    <body>
        <div class="card">
            <span class="badge">خطای اتصال به پایگاه داده</span>
            <h1>اتصال به پایگاه داده برقرار نشد</h1>
            <p>سیستم هسته مرکزی ونوکس نتوانست با مشخصات فعلی به دیتابیس متصل شود:</p>
            
            <div class="code-box"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>

            <?php if (!$isLocked): ?>
                <a href="/setup.php" class="btn-setup">
                    ورود به دستیار تنظیم آنلاین دیتابیس (Setup Wizard) &larr;
                </a>
            <?php else: ?>
                <p style="color: #fca5a5; font-size: 12px; margin-top: 10px;">
                    سیستم قبلاً قفل شده است. برای تغییر مشخصات دیتابیس، فایل <code>config/database_credentials.php</code> را در هاست ویرایش کنید.
                </p>
            <?php endif; ?>

            <div class="footer">Venux Core Ecosystem v2.0 &bull; core.venuxserver.com</div>
        </div>
    </body>
    </html>
    <?php
}
