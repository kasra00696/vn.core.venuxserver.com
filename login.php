<?php
/**
 * Venux Core - Admin Login Page
 * صفحه ورود به هسته مدیریت مرکزی اکوسیستم ونوکس
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/auth.php';

startSecureSession();

// اگر ادمین از قبل لاگین است، مستقیماً به صفحه کنترل برود
if (isAdminLoggedIn()) {
    header('Location: control/');
    exit;
}

$errorMessage = '';
$successMessage = '';
if (isset($_GET['installed'])) {
    $successMessage = 'پایگاه داده با موفقیت پیکربندی شد و سیستم قفل امنیتی فعال گردید. اکنون می‌توانید وارد شوید.';
}
$submittedUsername = '';

// پردازش فرم ورود ادمین
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    
    if (!verifyCsrfToken($submittedToken)) {
        $errorMessage = 'اعتبار نشست شما منقضی شده است. لطفاً صفحه را رفرش فرمایید.';
    } elseif (!is_string($_POST['username'] ?? null) || !is_string($_POST['password'] ?? null)) {
        $errorMessage = 'اطلاعات ورود نامعتبر است.';
    } else {
        $submittedUsername = trim($_POST['username']);
        $submittedPassword = $_POST['password'];

        $otp = is_string($_POST['otp'] ?? null) ? $_POST['otp'] : '';
        $loginResult = attemptAdminLogin($submittedUsername, $submittedPassword, $otp);

        if ($loginResult['success']) {
            header('Location: control/');
            exit;
        } else {
            $errorMessage = $loginResult['message'];
        }
    }
}

$csrfToken = generateCsrfToken();

// تشخیص تم اولیه در سمت سرور جهت حذف کامل فلش نور سفید
$savedThemeCookie = $_COOKIE['venux_theme'] ?? 'navy';
if ($savedThemeCookie === 'light') $savedThemeCookie = 'cream';
if ($savedThemeCookie === 'dark') $savedThemeCookie = 'navy';
$isDarkTheme = ($savedThemeCookie === 'navy');
$themeClass = $isDarkTheme ? 'dark' : 'cream';
$savedThemeCookie = $isDarkTheme ? 'navy' : 'cream';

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
    <title>ورود مدیران ارشد | Venux Core Control</title>

    <!-- لایه ۱ ضدفلاش تم (Anti-Flash Layer): اجرای سنکرون قبل از هر تگ دیگر -->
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

    <link rel="stylesheet" href="/assets/css/tailwind.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/core-ui.css">
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex flex-col justify-between font-sans selection:bg-blue-500/20 transition-colors duration-300 p-4 sm:p-6">

    <!-- نوار هدر باریک -->
    <header class="w-full max-w-5xl mx-auto flex items-center justify-between py-4">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-blue-600 to-cyan-500 flex items-center justify-center text-white shadow-lg shadow-blue-500/20 font-black text-lg">
                V
            </div>
            <div>
                <span class="text-sm font-black tracking-wide text-slate-800 dark:text-slate-100 block">VENUX CORE</span>
                <span class="text-[10px] text-slate-500 dark:text-slate-400 font-mono">Central Control Hub</span>
            </div>
        </div>

        <!-- دکمه تک‌آیکونه تغییر تم: دقیقاً یک آیکون بدون هیچ متن اضافه -->
        <button type="button" class="btn-theme-toggle w-10 h-10 rounded-2xl bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 flex items-center justify-center text-base hover:scale-105 active:scale-95 transition shadow-sm" title="تغییر تم" aria-label="Toggle Theme">
            <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
        </button>
    </header>

    <!-- کانتینر مرکزی ورود -->
    <main class="w-full flex items-center justify-center py-8">
        <div class="w-full max-w-md bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 sm:p-10 shadow-2xl relative overflow-hidden">
            
            <!-- بردر درخشان بالای کارت -->
            <div class="absolute top-0 right-0 left-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-indigo-600"></div>

            <div class="text-center mb-8">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-[11px] font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 mb-3">
                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                    <span>VENUX CORE v2.6</span>
                </div>
                <h1 class="text-xl sm:text-2xl font-black text-slate-900 dark:text-slate-50 tracking-tight">ورود مدیران ارشد</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">احراز هویت متمرکز و هاب مدیریت زیرساخت</p>
            </div>

            <!-- پیام خطا -->
            <?php if (!empty($errorMessage)): ?>
                <div class="mb-6 p-4 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-xs flex items-center gap-3">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <!-- پیام موفقیت -->
            <?php if (!empty($successMessage)): ?>
                <div class="mb-6 p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-xs flex items-center gap-3">
                    <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    <span><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php" id="loginForm" autocomplete="off" class="space-y-5">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">

                <!-- نام کاربری -->
                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2" for="username">
                        نام کاربری یا ایمیل مدیر
                    </label>
                    <div class="relative">
                        <input 
                            type="text" 
                            id="username" 
                            name="username" 
                            class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-3 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition pl-10" 
                            placeholder="admin" 
                            value="<?= htmlspecialchars($submittedUsername ?: 'admin', ENT_QUOTES, 'UTF-8'); ?>" 
                            required 
                            autofocus
                        >
                        <div class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                        </div>
                    </div>
                </div>

                <!-- رمز عبور -->
                <div>
                    <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2" for="password">
                        رمز عبور ورود
                    </label>
                    <div class="relative">
                        <input 
                            type="password" 
                            id="password" 
                            name="password" 
                            class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-3 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition pl-10" 
                            placeholder="••••••••" 
                            required
                        >
                        <button type="button" id="togglePassword" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition" aria-label="Toggle Password Visibility">
                            <svg id="eyeIcon" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        </button>
                    </div>
                </div>

                <!-- دکمه ورود -->
                <div>
                    <label class="block text-xs font-bold mb-2" for="admin-otp">کد یک‌بارمصرف (در صورت فعال بودن)</label>
                    <input class="w-full p-3 rounded-xl border border-slate-400 bg-transparent" type="text" name="otp" id="admin-otp" autocomplete="one-time-code" inputmode="numeric" maxlength="6" dir="ltr">
                </div>

                <button type="submit" id="submitBtn" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition">
                    <span>ورود به کنترل پنل</span>
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                </button>
            </form>
        </div>
    </main>

    <!-- فوتر ساده -->
    <footer class="w-full max-w-5xl mx-auto py-4 text-center text-xs text-slate-400">
        &copy; <?= date('Y'); ?> Venux Core Ecosystem &bull; کلیه حقوق محفوظ است.
    </footer>

    <script src="assets/js/app.js"></script>
    <script>
        // دکمه تغییر مشاهده رمز عبور
        const toggleBtn = document.getElementById('togglePassword');
        const passInput = document.getElementById('password');
        if (toggleBtn && passInput) {
            toggleBtn.addEventListener('click', () => {
                const isPass = passInput.getAttribute('type') === 'password';
                passInput.setAttribute('type', isPass ? 'text' : 'password');
            });
        }
    </script>
</body>
</html>
