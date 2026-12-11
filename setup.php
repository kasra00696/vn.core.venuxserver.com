<?php
/**
 * Venux Core - Web Database Setup & Security Lock Wizard
 * ویزارد تحت وب تنظیم، تست و قفل‌گذاری سخت‌افزاری پایگاه داده
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/config/database.php';

// ۱. بررسی قفل امنیتی: اگر قبلاً نصب شده باشد، دسترسی به این صفحه کاملاً مسدود است
if (isSystemLocked()) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>دسترسی مسدود است | Venux Core Security</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <link rel="stylesheet" href="assets/css/style.css">
    </head>
    <body class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex items-center justify-center p-4 font-sans">
        <div class="max-w-md w-full bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 text-center shadow-xl">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20 mb-4">
                <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                <span>SECURITY LOCK ACTIVE</span>
            </div>
            <h1 class="text-xl font-black text-slate-900 dark:text-slate-50 mb-2">ویزارد راه‌اندازی قفل است</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-6">
                به دلایل امنیتی، پس از اولین پیکربندی موفق، این صفحه به‌طور خودکار قفل می‌شود تا هیچ فردی از طریق اینترنت نتواند به مشخصات پایگاه داده دسترسی داشته باشد.
            </p>
            <div class="p-3.5 rounded-2xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 text-[11px] text-slate-500 dark:text-slate-400 text-right leading-relaxed mb-6">
                برای تغییر اتصال دیتابیس، تنظیمات اتصال را در cPanel ویرایش کنید.
            </div>
            <a href="login.php" class="w-full inline-flex items-center justify-center gap-2 py-3 px-4 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 transition">
                ورود به پنل مدیریت
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

header('Cache-Control: no-store');
$host = is_string($_POST['db_host'] ?? null) ? trim($_POST['db_host']) : (string)DB_HOST;
$port = is_string($_POST['db_port'] ?? null) ? trim($_POST['db_port']) : (string)DB_PORT;
$dbName = is_string($_POST['db_name'] ?? null) ? trim($_POST['db_name']) : (string)DB_NAME;
$dbUser = is_string($_POST['db_user'] ?? null) ? trim($_POST['db_user']) : (string)DB_USER;
$errorMessage = '';
$successMessage = '';
$adminEmail = '';

function writeSetupFile(string $name, string $content): void
{
    $target = __DIR__ . '/config/' . $name;
    $temporary = @tempnam(__DIR__ . '/config', '.setup-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create a temporary setup file.');
    }
    try {
        if (realpath(dirname($temporary)) !== realpath(dirname($target))
            || @file_put_contents($temporary, $content) !== strlen($content)
            || !@chmod($temporary, 0600) || !@rename($temporary, $target)) {
            throw new RuntimeException('Could not save ' . $name);
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

function setupDatabaseError(PDOException $error): string
{
    $nativeCode = (int)($error->errorInfo[1] ?? 0);
    $hint = match ($nativeCode) {
        1044 => 'کاربر دیتابیس به این پایگاه داده دسترسی ندارد. در cPanel کاربر را به دیتابیس اضافه کنید و مجوزهای نصب را بدهید.',
        1045, 1698 => 'MySQL نام کاربری یا رمز دیتابیس را نپذیرفت. نام کامل کاربر با پیشوند cPanel و رمز دیتابیس را بررسی کنید.',
        1049 => 'پایگاه داده پیدا نشد. نام کامل دیتابیس با پیشوند cPanel را وارد کنید.',
        1142, 1143, 1227 => 'کاربر دیتابیس مجوز اجرای این مرحله را ندارد. مجوزهای کاربر را در cPanel بررسی کنید.',
        1054, 1146 => 'ستون یا جدول مورد نیاز پیدا نشد. ساختار دیتابیس و کامل بودن فایل‌های همین نسخه را بررسی کنید.',
        1005, 1215, 1824, 3780 => 'MySQL نتوانست رابطه بین جدول‌ها را بسازد. ساختار جدول‌های موجود یا نسخه MySQL/MariaDB را بررسی کنید.',
        1064, 1071, 1273 => 'MySQL ساختار یکی از دستورهای نصب را نپذیرفت. نسخه MySQL/MariaDB و فایل SQL مشخص‌شده را بررسی کنید.',
        1062 => 'رکوردی با همین شناسه یا ایمیل از قبل وجود دارد.',
        2002, 2003, 2005 => 'اتصال به سرور دیتابیس برقرار نشد. آدرس و پورت MySQL را بررسی کنید. در هاست اشتراکی cPanel معمولاً از localhost استفاده می‌شود.',
        2006, 2013 => 'ارتباط با MySQL در میانه عملیات قطع شد. پس از برقراری اتصال دوباره تلاش کنید.',
        default => 'MySQL این مرحله را انجام نداد. کد خطا و نام مرحله برای پیگیری نمایش داده شده‌اند.',
    };
    $state = strtoupper((string)($error->errorInfo[0] ?? $error->getCode()));
    $code = $nativeCode > 0 ? (string)$nativeCode : (preg_match('/^[A-Z0-9]{5}$/D', $state) ? $state : '');
    return $hint . ($code !== '' ? " (کد خطا: {$code})" : '');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    $dbPass = $_POST['db_pass'] ?? '';
    $adminEmail = is_string($_POST['admin_email'] ?? null) ? trim($_POST['admin_email']) : '';
    $adminPassword = is_string($_POST['admin_password'] ?? null) ? $_POST['admin_password'] : '';

    if (!in_array($action, ['test', 'save'], true) || !preg_match('/^[a-zA-Z0-9._:-]+$/D', $host)
        || !in_array($host, ['localhost', '127.0.0.1', '::1', (string)DB_HOST], true)
        || !is_string($dbPass) || $dbPass === ''
        || !preg_match('/^[0-9]{1,5}$/D', $port) || (int)$port < 1 || (int)$port > 65535
        || !preg_match('/^[a-zA-Z0-9_$-]+$/D', $dbName) || $dbUser === '') {
        $errorMessage = 'مشخصات اتصال معتبر را وارد کنید. برای دیتابیس محلی هاست، localhost را وارد کنید.';
    } elseif ($action === 'save' && (strlen($adminEmail) > 191 || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)
        || strlen($adminPassword) < 12 || strlen($adminPassword) > 72 || str_contains($adminPassword, "\0"))) {
        $errorMessage = 'ایمیل معتبر و رمز مدیر بین ۱۲ تا ۷۲ بایت لازم است.';
    } else {
        $guard = null;
        $step = 'اتصال به دیتابیس';
        $hint = 'فعال بودن MySQL و افزونه pdo_mysql را در cPanel بررسی کنید.';
        try {
            if ($action === 'save') {
                $step = 'آماده‌سازی نصب';
                $hint = 'PHP باید اجازه ساخت فایل قفل در پوشه config را داشته باشد.';
                $guard = @fopen(__DIR__ . '/config/.setup.guard.lock', 'c');
                if (!$guard || !flock($guard, LOCK_EX)) {
                    throw new RuntimeException('Could not lock installation.');
                }
                clearstatcache();
                if (isSystemLocked()) {
                    $hint = 'ویزارد قفل است. از صفحه ورود وارد پنل شوید.';
                    throw new RuntimeException('Installation is locked or already complete.');
                }
            }
            $step = 'اتصال به دیتابیس';
            $hint = 'فعال بودن افزونه pdo_mysql را در cPanel بررسی کنید.';
            if (!class_exists(PDO::class) || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
                throw new RuntimeException('PDO MySQL driver is unavailable.');
            }
            $pdo = connectCoreDatabase($host, $port, $dbName, $dbUser, $dbPass);
            if ($action === 'test') {
                $successMessage = 'اتصال به پایگاه داده برقرار شد.';
            } else {
                foreach (['database.sql', 'migrations/20261201_integrations.sql', 'migrations/20261211_browser_sessions.sql'] as $schema) {
                    $step = "خواندن فایل {$schema}";
                    $hint = 'این فایل در مسیر مورد انتظار موجود نیست یا PHP اجازه خواندن آن را ندارد.';
                    $sql = @file_get_contents(__DIR__ . '/' . $schema);
                    if ($sql === false) {
                        throw new RuntimeException('Missing installation schema: ' . $schema);
                    }
                    $sql = preg_replace('/^--[^\r\n]*$/m', '', $sql);
                    foreach (explode(';', $sql) as $index => $statement) {
                        if (trim($statement) !== '') {
                            $step = "اجرای دستور " . ($index + 1) . " در {$schema}";
                            if (preg_match('/^\s*(?:CREATE TABLE IF NOT EXISTS|INSERT INTO)\s+`([a-z0-9_]+)`/i', $statement, $match)) {
                                $step .= " (جدول {$match[1]})";
                            }
                            $hint = 'ساختار دیتابیس و نسخه فایل SQL را بررسی کنید.';
                            $pdo->exec($statement);
                        }
                    }
                }
                $step = 'آماده‌سازی حساب مدیر';
                $hint = 'ساختار جدول مدیران و دسترسی کاربر دیتابیس را بررسی کنید.';
                $stmt = $pdo->prepare('SELECT 1 FROM admins WHERE email = ? OR username = ? LIMIT 1');
                $stmt->execute([$adminEmail, $adminEmail]);
                if ($stmt->fetchColumn()) {
                    $hint = 'این ایمیل قبلاً برای ورود یک مدیر استفاده شده است. ایمیل دیگری برای مدیر جدید وارد کنید.';
                    throw new RuntimeException('The new administrator must use a distinct email.');
                }
                $adminUsername = $pdo->query('SELECT 1 FROM admins LIMIT 1')->fetchColumn()
                    ? 'admin_' . bin2hex(random_bytes(8)) : 'admin';
                $pdo->prepare("INSERT INTO admins (username, email, password_hash, display_name, role, permissions, status)
                    VALUES (?, ?, ?, 'مدیر کل ونوکس', 'super_admin', ?, 'active')")
                    ->execute([$adminUsername, $adminEmail, password_hash($adminPassword, PASSWORD_BCRYPT), '["*"]']);

                $credentials = [
                    'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_NAME' => $dbName,
                    'DB_USER' => $dbUser, 'DB_PASS' => $dbPass, 'DB_CHARSET' => DB_CHARSET,
                ];
                $content = "<?php\nif (!defined('VENUX_CORE')) { exit; }\n";
                foreach ($credentials as $key => $value) {
                    $content .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
                }
                $step = 'ذخیره تنظیمات اتصال (database_credentials.php)';
                $hint = 'مالکیت و مجوز نوشتن پوشه config و فضای خالی هاست را بررسی کنید.';
                writeSetupFile('database_credentials.php', $content);
                $step = 'ایجاد قفل نهایی (installed.lock)';
                writeSetupFile('installed.lock', date(DATE_ATOM));
                $successMessage = 'نصب کامل شد.';
            }
        } catch (Throwable $e) {
            error_log('Core installation: ' . $e->getMessage());
            $errorMessage = $step . ' انجام نشد. ' . ($e instanceof PDOException ? setupDatabaseError($e) : $hint);
        } finally {
            if (is_resource($guard)) {
                fclose($guard);
            }
        }
        if ($action === 'save' && $errorMessage === '') {
            header('Location: login.php?installed=1', true, 303);
            exit;
        }
    }
}


$savedThemeCookie = $_COOKIE['venux_theme'] ?? 'navy';
if ($savedThemeCookie === 'light') $savedThemeCookie = 'cream';
if ($savedThemeCookie === 'dark') $savedThemeCookie = 'navy';
$isDarkTheme = ($savedThemeCookie === 'navy');
$themeClass = $isDarkTheme ? 'dark' : 'cream';

if (!function_exists('getVenuxThemeToggleSvg')) {
    function getVenuxThemeToggleSvg($isDark) {
        if ($isDark) {
            return '<svg class="w-4 h-4 text-amber-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path></svg>';
        }
        return '<svg class="w-4 h-4 text-slate-700 dark:text-slate-300 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>';
    }
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= $themeClass; ?>" data-theme="<?= $savedThemeCookie; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ویزارد تنظیم پایگاه داده | Venux Core</title>

    <!-- لایه ۱ ضدفلاش تم (Anti-Flash Layer) -->
    <script>
        (function() {
            var theme = 'navy';
            try {
                var stored = localStorage.getItem('venux_theme');
                if (stored) {
                    theme = stored;
                } else {
                    var match = document.cookie.match(/(?:^|;\s*)venux_theme=([^;]+)/);
                    if (match) theme = match[1];
                }
            } catch(e) {}
            if (theme === 'light') theme = 'cream';
            if (theme === 'dark') theme = 'navy';
            var isDark = (theme === 'navy');
            var docEl = document.documentElement;
            docEl.setAttribute('data-theme', theme);
            if (isDark) {
                docEl.classList.add('dark');
                docEl.classList.remove('cream');
            } else {
                docEl.classList.remove('dark');
                docEl.classList.add('cream');
            }
            try {
                document.cookie = "venux_theme=" + theme + ";path=/;max-age=31536000;SameSite=Lax";
            } catch(e) {}
        })();
    </script>
    <style>
        html[data-theme="navy"], html.dark { background-color: #070B16 !important; color-scheme: dark; }
        html[data-theme="cream"], html.cream { background-color: #EFE7DB !important; color-scheme: light; }
        body[data-theme="navy"], body.dark { background-color: #070B16 !important; color: #F8FAFC !important; }
        body[data-theme="cream"], body.cream { background-color: #EFE7DB !important; color: #0F172A !important; }
    </style>

    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    colors: {
                        cream: { bg: '#EFE7DB', surface: '#F8F3EA', card: '#FAF6EF' },
                        navy: { bg: '#070B16', surface: '#0E1726', card: '#0F1B2E' }
                    }
                }
            }
        }
    </script>
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex flex-col justify-between font-sans selection:bg-blue-500/20 transition-colors duration-300 p-4 sm:p-6">

    <header class="w-full max-w-5xl mx-auto flex items-center justify-between py-4">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-blue-600 to-cyan-500 flex items-center justify-center text-white shadow-lg shadow-blue-500/20 font-black text-lg">
                V
            </div>
            <div>
                <span class="text-sm font-black tracking-wide text-slate-800 dark:text-slate-100 block">VENUX CORE</span>
                <span class="text-[10px] text-slate-500 dark:text-slate-400 font-mono">Setup Wizard</span>
            </div>
        </div>

        <button type="button" class="btn-theme-toggle w-10 h-10 rounded-2xl bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 flex items-center justify-center text-base hover:scale-105 active:scale-95 transition shadow-sm" title="تغییر تم" aria-label="Toggle Theme">
            <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
        </button>
    </header>

    <main class="w-full flex items-center justify-center py-8">
        <div class="w-full max-w-lg bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 sm:p-10 shadow-2xl relative overflow-hidden">
            
            <div class="absolute top-0 right-0 left-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-indigo-600"></div>

            <div class="text-center mb-6">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-[11px] font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 mb-3">
                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                    <span>DATABASE INITIALIZATION</span>
                </div>
                <h1 class="text-xl sm:text-2xl font-black text-slate-900 dark:text-slate-50 tracking-tight">تنظیم پایگاه داده</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                    مشخصات اتصال دیتابیس و حساب مدیر اولیه را وارد کنید.
                </p>
            </div>

            <?php if (!empty($errorMessage)): ?>
                <div role="alert" class="mb-6 p-4 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-xs flex items-center gap-3">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <?php if (!empty($successMessage)): ?>
                <div class="mb-6 p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-xs flex items-center gap-3">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    <span><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="setup.php" autocomplete="off" class="space-y-4">

                <div class="grid grid-cols-3 gap-3">
                    <div class="col-span-2">
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="db_host">هاست دیتابیس</label>
                        <input type="text" id="db_host" name="db_host" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" value="<?= htmlspecialchars($host, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="db_port">پورت</label>
                        <input type="text" id="db_port" name="db_port" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-3 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" value="<?= htmlspecialchars($port, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="db_name">نام پایگاه داده</label>
                    <input type="text" id="db_name" name="db_name" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" value="<?= htmlspecialchars($dbName, ENT_QUOTES, 'UTF-8'); ?>" required>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="db_user">نام کاربری دیتابیس</label>
                    <input type="text" id="db_user" name="db_user" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" value="<?= htmlspecialchars($dbUser, ENT_QUOTES, 'UTF-8'); ?>" required>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="db_pass">رمز عبور دیتابیس</label>
                    <div class="relative">
                        <input type="password" id="db_pass" name="db_pass" autocomplete="off" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition text-left font-mono pl-10" dir="ltr" placeholder="••••••••••••" required>
                        <button type="button" id="togglePassword" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition" aria-label="Toggle Password">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        </button>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="admin_email">ایمیل مدیر</label>
                    <input type="email" id="admin_email" name="admin_email" autocomplete="email" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" placeholder="admin@example.com" value="<?= htmlspecialchars($adminEmail, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" for="admin_password">رمز عبور مدیر</label>
                    <input type="password" id="admin_password" name="admin_password" autocomplete="new-password" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition text-left font-mono" dir="ltr" placeholder="••••••••••••">
                    <p class="mt-1.5 text-[11px] text-slate-500 dark:text-slate-400">برای نصب نهایی ایمیل و رمز مدیر جدید را وارد کنید. پس از نصب با همین ایمیل وارد شوید.</p>
                </div>

                <div class="grid grid-cols-2 gap-3 pt-2">
                    <button type="submit" name="action" value="test" class="inline-flex items-center justify-center gap-1.5 py-3 px-4 rounded-2xl text-xs font-bold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition">
                        تست اتصال
                    </button>
                    <button type="submit" name="action" value="save" class="inline-flex items-center justify-center gap-1.5 py-3 px-4 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 transition">
                        تست و ذخیره نهایی
                    </button>
                </div>
            </form>

            <div class="mt-6 pt-4 border-t border-slate-100 dark:border-slate-800/80 text-[11px] text-slate-400 leading-relaxed">
                <b>قفل خودکار امنیتی:</b> پس از کلیک روی «تست و ذخیره نهایی»، دیتابیس پیکربندی شده، جدول <code>admins</code> آماده گردیده و فایل قفل سخت‌افزاری ایجاد می‌شود.
            </div>

        </div>
    </main>

    <footer class="w-full max-w-5xl mx-auto py-4 text-center text-xs text-slate-400">
        &copy; <?= date('Y'); ?> Venux Core Ecosystem &bull; Setup & Security
    </footer>

    <script src="assets/js/app.js"></script>
    <script>
        const toggleBtn = document.getElementById('togglePassword');
        const passInput = document.getElementById('db_pass');
        if (toggleBtn && passInput) {
            toggleBtn.addEventListener('click', () => {
                const isPass = passInput.getAttribute('type') === 'password';
                passInput.setAttribute('type', isPass ? 'text' : 'password');
            });
        }
    </script>
</body>
</html>
