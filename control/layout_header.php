<?php
if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../core/ModuleManager.php';
requireAdminAuth('../login.php');
require_once __DIR__ . '/../includes/schema_migrations.php';

$pdo = getDBConnection();
$panelAssetVersion = rawurlencode(coreReleaseId());
$currentAdmin = getCurrentAdmin();
$csrfToken = generateCsrfToken();
$currentPage = basename($_SERVER['PHP_SELF']);

$alertSuccess = is_string($_GET['msg'] ?? null) ? $_GET['msg'] : '';
$alertError = is_string($_GET['err'] ?? null) ? $_GET['err'] : '';

// تعیین تم در سطح سرور جهت جلوگیری ۱۰۰٪ از پرش رنگ سفید (Anti-Flash Architecture)
$savedThemeCookie = $_COOKIE['venux_theme'] ?? 'cream';
if ($savedThemeCookie === 'light') $savedThemeCookie = 'cream';
if ($savedThemeCookie === 'dark') $savedThemeCookie = 'navy';
$isDarkTheme = ($savedThemeCookie === 'navy');
$themeClass = $isDarkTheme ? 'dark' : 'cream';
$savedThemeCookie = $isDarkTheme ? 'navy' : 'cream';
$canManageSettings = hasAdminPermission('settings.manage');
$showGatewaySettings = hasAdminPermission('finance.manage') && VenuxModuleManager::isModuleEnabled('payment_zarinpal');
$showSms = hasAdminPermission('sms.view') && VenuxModuleManager::isModuleEnabled('sms_kavenegar');

function getVenuxThemeToggleSvg($isDark) {
    if ($isDark) {
        return '<svg class="w-4 h-4 text-amber-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path></svg>';
    }
    return '<svg class="w-4 h-4 text-slate-700 dark:text-slate-300 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>';
}

// پیام‌های سیستمی ترجمه‌شده
$msgMap = [
    'admin_created'   => 'مدیر جدید با موفقیت ایجاد شد.',
    'admin_updated'   => 'مشخصات و دسترسی‌های مدیر با موفقیت به‌روزرسانی شد.',
    'admin_deleted'   => 'حساب مدیر با موفقیت حذف گردید.',
    'admin_toggled'   => 'وضعیت حساب مدیر با موفقیت تغییر کرد.',
    'user_status'      => 'وضعیت کاربر با موفقیت تغییر یافت.',
    'user_created'     => 'کاربر جدید با موفقیت ایجاد گردید.',
    'wallet_adjusted'  => 'موجودی کیف پول کاربر با موفقیت ویرایش شد و تراکنش ثبت گردید.',
    'user_updated'     => 'مشخصات کاربر با موفقیت به‌روزرسانی شد.',
    'password_changed' => 'رمز عبور کاربر با موفقیت تغییر یافت.',
    'sessions_killed'  => 'تمامی نشست‌ها و توکن‌های فعال کاربر با موفقیت ابطال شد.',
    'module_enabled'   => 'ماژول با موفقیت فعال گردید.',
    'module_disabled'  => 'ماژول با موفقیت غیرفعال گردید.'
];

$errMap = [
    'access_denied'      => 'شما مجوز دسترسی به این بخش را ندارید!',
    'cannot_delete_self' => 'شما نمی‌توانید حساب کاربری خودتان را حذف کنید.',
    'user_not_found'     => 'کاربر مورد نظر یافت نشد.',
    'invalid_data'       => 'اطلاعات ارسالی نامعتبر یا ناقص است.',
    'module_save_failed' => 'وضعیت ماژول ذخیره نشد. وضعیت اتصال پایگاه داده و لاگ PHP را بررسی کنید.',
    'wallet_adjustment_failed' => 'تغییر موجودی کیف پول ثبت نشد.',
    'balance_changed'    => 'موجودی تغییر کرده است. مبلغ و تراز را دوباره بررسی کنید.',
    'adjustment_mismatch' => 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.',
    'insufficient_funds' => 'موجودی کیف پول کاربر برای کسر کافی نیست.',
    'csrf_error'         => 'خطای امنیتی CSRF: توکن امنیتی نامعتبر یا منقضی شده است. لطفاً صفحه را تازه‌سازی نمایید.'
];

$displaySuccess = $msgMap[$alertSuccess] ?? $alertSuccess;
$displayError = $errMap[$alertError] ?? $alertError;
$adjustmentReference = $_GET['ref'] ?? '';
$showAdjustmentReference = $alertSuccess === 'wallet_adjusted' && is_string($adjustmentReference)
    && preg_match('/^ADJ-[a-f0-9]{64}$/D', $adjustmentReference);

// نگاشت آیکون‌های وکتور خطی مونوکروم (Strict Zero-Emoji Rule)
function getVenuxNavSvg($key) {
    $icons = [
        'dashboard' => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"></rect><rect x="14" y="3" width="7" height="7" rx="1.5"></rect><rect x="14" y="14" width="7" height="7" rx="1.5"></rect><rect x="3" y="14" width="7" height="7" rx="1.5"></rect></svg>',
        'users'     => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>',
        'finance'   => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>',
        'admins'    => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>',
        'modules'   => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>',
        'invoices'  => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>',
        'sms'       => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>',
        'settings'  => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><circle cx="12" cy="12" r="3"></circle></svg>',
        'key'       => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>',
        'health'    => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M22 12h-4l-3 9L9 3l-3 9H2"></path></svg>',
        'docs'      => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>',
        'logout'    => '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>'
    ];
    return $icons[$key] ?? $icons['modules'];
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= $themeClass; ?>" data-theme="<?= $savedThemeCookie; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($pageTitle ?? 'کنترل پنل مرکزی', ENT_QUOTES, 'UTF-8'); ?> | Venux</title>

    <!-- لایه ۱ ضدفلاش تم (Anti-Flash Layer): اجرای سنکرون قبل از بارگیری هر اسکریپت یا استایل خارجی -->
    <script>
        (function() {
            var theme = 'cream';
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
        /* استایل‌های بحرانی برای جلوگیری مطلق از سفید شدن صفحه در زمان بارگذاری */
        html[data-theme="navy"], html.dark { background-color: #070B16 !important; color-scheme: dark; }
        html[data-theme="cream"], html.cream { background-color: #EFE7DB !important; color-scheme: light; }
        body[data-theme="navy"], body.dark { background-color: #070B16 !important; color: #F8FAFC !important; }
        body[data-theme="cream"], body.cream { background-color: #EFE7DB !important; color: #0F172A !important; }
    </style>

    <!-- کتابخانه Tailwind CSS جهت استایل‌دهی فلوئید و مدرن -->
    <link rel="stylesheet" href="/assets/css/tailwind.css?v=<?= $panelAssetVersion ?>">
    <link rel="stylesheet" href="/assets/css/style.css?v=<?= $panelAssetVersion ?>">
    
    <style>
        * {
            font-family: 'Vazirmatn', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
        }

        [data-theme="cream"], [data-theme="light"] {
            --bg-base: #EFE7DB;
            --bg-surface: #F8F3EA;
            --bg-card: #FAF6EF;
            --border-subtle: #DECDBE;
            --border-hover: #2563EB;
            
            --text-primary: #0F172A;
            --text-secondary: #475569;
            --text-muted: #7C7164;
            
            --accent-vivid: #2563EB;
            --accent-vivid-soft: rgba(37, 99, 235, 0.08);
            --accent-primary: #0F172A;
            --accent-hover: #1E293B;

            --status-live: #059669;

            --gold-gradient: linear-gradient(135deg, #FDE68A 0%, #F59E0B 100%);
            --gold-text: #78350F;
        }

        [data-theme="navy"], [data-theme="dark"] {
            --bg-base: #070B16;
            --bg-surface: #0E1726;
            --bg-card: #0F1B2E;
            --border-subtle: rgba(255, 255, 255, 0.08);
            --border-hover: rgba(56, 189, 248, 0.35);
            
            --text-primary: #F8FAFC;
            --text-secondary: #94A3B8;
            --text-muted: #64748B;
            
            --accent-vivid: #06B6D4;
            --accent-vivid-soft: rgba(6, 182, 212, 0.15);
            --accent-primary: #0284C7;
            --accent-hover: #0369A1;

            --status-live: #10B981;

            --gold-gradient: linear-gradient(135deg, #1E293B 0%, #0F172A 100%);
            --gold-text: #F8FAFC;
        }

    </style>
    <link rel="stylesheet" href="/assets/css/core-ui.css?v=<?= $panelAssetVersion ?>">
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="min-h-screen bg-[var(--bg-base)] text-[var(--text-primary)] antialiased flex w-full relative overflow-x-clip">
    <a class="skip-to-content" href="#main-content">رفتن به محتوای اصلی</a>

    <dialog id="sideDrawer" aria-labelledby="drawer-title">
        <div class="mb-4 flex items-center justify-between gap-3">
            <h2 id="drawer-title" class="font-bold">منوی مدیریت</h2>
            <form method="dialog">
                <button type="submit" class="vn-panel-icon" aria-label="بستن منو" autofocus>
                    <svg aria-hidden="true" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </form>
        </div>
        <?php $persistentNav = false; require __DIR__.'/navigation.php'; ?>
    </dialog>

    <aside class="vn-admin-sidebar" aria-label="سایدبار پنل مدیریت">
        <div class="vn-sidebar-brand">
            <span class="vn-sidebar-mark" aria-hidden="true">VX</span>
            <bdi class="vn-sidebar-name">Venux Core</bdi>
        </div>
        <button type="button" id="btnSidebarToggle" aria-expanded="false" aria-controls="sideDrawer" aria-haspopup="dialog" class="vn-panel-icon" aria-label="باز کردن منوی کامل">
            <svg aria-hidden="true" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"></path></svg>
        </button>
        <?php $persistentNav = true; require __DIR__.'/navigation.php'; ?>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-subtle)] bg-[var(--bg-card)] px-3 py-2 sm:px-8">
            <h1 class="min-w-0 break-words text-lg font-extrabold sm:text-xl"><?= htmlspecialchars($pageTitle ?? 'پنل مدیریت', ENT_QUOTES, 'UTF-8'); ?></h1>

            <div class="flex items-center gap-2">
                <button id="vn-search-open" hidden type="button" aria-label="جست‌وجو در پنل" aria-haspopup="dialog" aria-keyshortcuts="Control+k Meta+k">جست‌وجو <kbd>Ctrl K</kbd></button>
                <button type="button" class="btn-theme-toggle vn-panel-icon" title="تغییر تم" aria-label="تغییر تم">
                    <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
                </button>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken; ?>">
                    <button type="submit" class="vn-panel-icon px-2 text-xs font-bold" aria-label="خروج از پنل">
                        <span aria-hidden="true"><?= getVenuxNavSvg('logout'); ?></span>
                        <span class="hidden sm:inline">خروج</span>
                    </button>
                </form>
            </div>
        </header>

        <!-- کانتینر محتوای صفحات -->
        <dialog id="vn-search" aria-labelledby="vn-search-title">
            <form method="dialog" class="vn-row"><h2 id="vn-search-title">دسترسی سریع</h2><button aria-label="بستن جست‌وجو">×</button></form>
            <input class="vn-field" aria-label="جست‌وجو در پنل" type="search" placeholder="نام صفحه، کاربر یا فاکتور…" autocomplete="off">
            <p class="text-sm" role="status"></p>
            <ul></ul>
        </dialog>
        <script defer src="/assets/js/core-search.js?v=<?= $panelAssetVersion ?>"></script>
        <main id="main-content" tabindex="-1" class="flex-1 p-3 sm:p-8 space-y-6 max-w-7xl w-full mx-auto">

            <?php if (!empty($displaySuccess)): ?>
                <div class="flex items-center gap-3 p-4 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 text-xs font-bold shadow-sm">
                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
                    <span><?= htmlspecialchars($displaySuccess, ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($showAdjustmentReference): ?>
                            شماره ثبت <bdi class="break-all"><?= htmlspecialchars($adjustmentReference) ?></bdi>
                        <?php endif; ?>
                    </span>
                </div>
            <?php endif; ?>

            <?php if (!empty($displayError)): ?>
                <div class="flex items-center gap-3 p-4 rounded-2xl border border-red-500/30 bg-red-500/10 text-red-600 text-xs font-bold shadow-sm">
                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                    <span><?= htmlspecialchars($displayError, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            <?php endif; ?>
