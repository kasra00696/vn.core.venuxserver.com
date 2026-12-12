<?php
/**
 * Venux Core v2.6 - Control Panel Shared Header & Sidebar
 * سازگار ۱۰۰٪ با سیستم طراحی فراگیر ونوکس (Venux Universal Design System v2.6)
 * بدون ایموجی متنی، پالت دوگانه کرمی و دارک سرمه‌ای، معماری واکنش‌گرا Mobile-First
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../core/ModuleManager.php';
requireAdminAuth('../login.php');

$pdo = getDBConnection();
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
    <link rel="stylesheet" href="/assets/css/tailwind.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&display=swap');
        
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

        .apple-glass {
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
        }
    </style>
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="min-h-screen bg-[var(--bg-base)] text-[var(--text-primary)] antialiased flex w-full relative overflow-x-hidden">
    <a class="skip-to-content" href="#main-content">رفتن به محتوای اصلی</a>

    <!-- ===================================================================== -->
    <!-- ۱. منوی کشویی روان موبایل (Off-Canvas Drawer RTL)                       -->
    <!-- ===================================================================== -->
    <div id="drawerBackdrop" class="fixed inset-0 bg-black/50 backdrop-blur-sm z-40 hidden transition-opacity duration-300 opacity-0 cursor-pointer"></div>

    <aside id="sideDrawer" inert class="fixed top-0 right-0 h-full w-72 max-w-[85vw] bg-[var(--bg-card)] border-l border-[var(--border-subtle)] z-50 transform translate-x-full transition-transform duration-300 ease-out p-5 flex flex-col justify-between shadow-2xl overflow-y-auto">
        <div class="space-y-6">
            
            <!-- هدر برند در دراور -->
            <div class="flex items-center justify-between pb-4 border-b border-[var(--border-subtle)]">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-xl bg-[var(--accent-vivid)] text-white flex items-center justify-center font-black text-xs shadow-sm">
                        VX
                    </div>
                    <div>
                        <span class="font-bold text-sm block">Venux</span>
                        <span class="text-[10px] text-[var(--text-muted)] font-mono">Venux Core v2.6</span>
                    </div>
                </div>
                <button type="button" id="sidebarCloseBtn" class="w-8 h-8 rounded-xl border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors" aria-label="بستن منو">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <!-- منوهای اصلی -->
            <nav class="space-y-1.5 text-xs font-semibold">
                <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 mb-1">هسته مرکزی ونوکس</span>
                
                <a href="index.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'index.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('dashboard'); ?>
                    <span>داشبورد مرکزی</span>
                </a>

                <?php if (hasAdminPermission('users.view')): ?>
                <a href="users.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'users.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('users'); ?>
                    <span>مدیریت کاربران</span>
                </a>
                <?php endif; ?>

                <?php if (hasAdminPermission('finance.view')): ?>
                <a href="finance.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'finance.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('finance'); ?>
                    <span>میز مالی و کیف پول</span>
                </a>
                <?php endif; ?>

                <?php if (hasAdminPermission('admins.view')): ?>
                <a href="admins.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'admins.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('admins'); ?>
                    <span>مدیران و سطوح دسترسی</span>
                </a>
                <?php endif; ?>

                <!-- ماژول‌های فعال اکوسیستم -->
                <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 pt-3 mb-1 border-t border-[var(--border-subtle)]">ماژول‌ها و درگاه‌ها</span>
                
                <?php if ($canManageSettings): ?>
                <a href="modules.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'modules.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('modules'); ?>
                    <span>مدیریت ماژول‌ها</span>
                </a>
                <?php endif; ?>

                <?php if (hasAdminPermission('finance.view')): ?>
                <a href="invoices.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'invoices.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('invoices'); ?>
                    <span>فاکتورها و پرداخت‌ها</span>
                </a>
                <?php endif; ?>
                <?php if ($showGatewaySettings): ?>
                <a href="settings.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('settings'); ?>
                    <span>تنظیمات درگاه زرین‌پال</span>
                </a>
                <?php endif; ?>

                <?php if ($showSms): ?>
                <a href="sms.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'sms.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('sms'); ?>
                    <span>پیامک و لاگ‌ها (کاوه‌نگار)</span>
                </a>
                <?php endif; ?>

                <?php if ($canManageSettings && VenuxModuleManager::isModuleEnabled('password_reset')): ?>
                <a href="password_reset_settings.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'password_reset_settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('key'); ?>
                    <span>تنظیمات بازیابی رمز عبور</span>
                </a>
                <?php endif; ?>

                <!-- پایش و کتابچه -->
                <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 pt-3 mb-1 border-t border-[var(--border-subtle)]">پیکربندی و سیستم</span>
                
                <?php if ($canManageSettings): ?>
                <a href="health.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'health.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('health'); ?>
                    <span>سلامت سرور و پایگاه داده</span>
                </a>
                <?php endif; ?>

                <a href="account_security.php" class="block px-3 py-2 rounded-xl hover:bg-[var(--bg-surface)] text-sm">امنیت حساب مدیر</a>

                <a href="api_docs.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'api_docs.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                    <?= getVenuxNavSvg('docs'); ?>
                    <span>مستندات و کتابچه API</span>
                </a>
            </nav>
        </div>

        <!-- فوتر دراور موبایل -->
        <div class="pt-4 border-t border-[var(--border-subtle)] space-y-3">
            <div class="p-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center justify-between">
                <div class="flex items-center gap-2.5">
                    <div class="w-8 h-8 rounded-xl bg-slate-900 text-white font-bold flex items-center justify-center text-xs">
                        <?= htmlspecialchars(mb_substr($currentAdmin['display_name'] ?? $currentAdmin['username'], 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <div>
                        <span class="text-xs font-bold block leading-none text-[var(--text-primary)]"><?= htmlspecialchars($currentAdmin['display_name'] ?? $currentAdmin['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span class="text-[9px] text-[var(--text-muted)]"><?= htmlspecialchars(strtoupper($currentAdmin['role']), ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                </div>
                <button type="button" class="btn-theme-toggle w-8 h-8 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-xs" title="تغییر تم" aria-label="تغییر تم">
                    <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
                </button>
            </div>

            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken; ?>">
                <button type="submit" aria-label="خروج از پنل" class="flex items-center justify-center gap-2 p-2.5 rounded-xl text-red-500 hover:bg-red-500/10 text-xs font-bold transition-colors">
                    <?= getVenuxNavSvg('logout'); ?>
                    <span>خروج از پنل</span>
                </button>
            </form>
        </div>
    </aside>

    <!-- ===================================================================== -->
    <!-- ۲. سایدبار ثابت دسکتاپ (Fixed Sidebar w-64)                             -->
    <!-- ===================================================================== -->
    <aside class="hidden lg:flex flex-col justify-between w-64 shrink-0 h-screen sticky top-0 border-l border-[var(--border-subtle)] bg-[var(--bg-card)] p-5 select-none overflow-y-auto z-30">
        <div class="space-y-6">
            
            <!-- لوگو و برند ونوکس -->
            <div class="flex items-center gap-3 pb-4 border-b border-[var(--border-subtle)]">
                <div class="w-9 h-9 rounded-2xl bg-[var(--accent-primary)] text-white flex items-center justify-center font-black text-sm shadow-sm">
                    VX
                </div>
                <div>
                    <div class="flex items-center gap-1.5">
                        <span class="font-extrabold text-sm block leading-tight">Venux</span>
                        <span class="w-2 h-2 rounded-full bg-[var(--status-live)] animate-pulse" title="هسته آنلاین است"></span>
                    </div>
                    <span class="text-[10px] text-[var(--text-muted)] font-mono">Venux Core v2.6</span>
                </div>
            </div>

            <!-- بخش ۱: منوی اصلی هسته -->
            <div>
                <span class="text-[10px] font-bold text-[var(--text-muted)] tracking-wider block px-3 mb-2">هسته مرکزی</span>
                <nav class="space-y-1 text-xs font-semibold">
                    <a href="index.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'index.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('dashboard'); ?>
                        <span>داشبورد مرکزی</span>
                    </a>

                    <?php if (hasAdminPermission('users.view')): ?>
                    <a href="users.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'users.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('users'); ?>
                        <span>مدیریت کاربران</span>
                    </a>
                    <?php endif; ?>

                    <?php if (hasAdminPermission('finance.view')): ?>
                    <a href="finance.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'finance.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('finance'); ?>
                        <span>میز مالی و کیف پول</span>
                    </a>
                    <?php endif; ?>

                    <?php if (hasAdminPermission('admins.view')): ?>
                    <a href="admins.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'admins.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('admins'); ?>
                        <span>مدیریت مدیران و نقش‌ها</span>
                    </a>
                    <?php endif; ?>
                </nav>
            </div>

            <!-- بخش ۲: ماژول‌ها و درگاه‌ها -->
            <div>
                <span class="text-[10px] font-bold text-[var(--text-muted)] tracking-wider block px-3 mb-2">ماژول‌ها و افزونه‌ها</span>
                <nav class="space-y-1 text-xs font-semibold">
                    <?php if ($canManageSettings): ?>
                    <a href="modules.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'modules.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('modules'); ?>
                        <span>مدیریت ماژول‌ها</span>
                    </a>
                    <?php endif; ?>

                    <?php if (hasAdminPermission('finance.view')): ?>
                    <a href="invoices.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'invoices.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('invoices'); ?>
                        <span>فاکتورها و پرداخت‌ها</span>
                    </a>
                    <?php endif; ?>
                    <?php if ($showGatewaySettings): ?>
                    <a href="settings.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('settings'); ?>
                        <span>تنظیمات درگاه زرین‌پال</span>
                    </a>
                    <?php endif; ?>

                    <?php if ($showSms): ?>
                    <a href="sms.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'sms.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('sms'); ?>
                        <span>پیامک و اطلاع‌رسانی</span>
                    </a>
                    <?php endif; ?>

                    <?php if ($canManageSettings && VenuxModuleManager::isModuleEnabled('password_reset')): ?>
                    <a href="password_reset_settings.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'password_reset_settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('key'); ?>
                        <span>تنظیمات بازیابی رمز</span>
                    </a>
                    <?php endif; ?>
                </nav>
            </div>

            <!-- بخش ۳: پایش سرور و سیستم -->
            <div>
                <span class="text-[10px] font-bold text-[var(--text-muted)] tracking-wider block px-3 mb-2">سیستم و زیرساخت</span>
                <nav class="space-y-1 text-xs font-semibold">
                    <?php if ($canManageSettings): ?>
                    <a href="health.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'health.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('health'); ?>
                        <span>وضعیت سلامت سرور</span>
                    </a>
                    <?php endif; ?>
                    <a href="account_security.php" class="block px-3 py-2 rounded-xl hover:bg-[var(--bg-surface)] text-sm">امنیت حساب مدیر</a>
                    <a href="api_docs.php" class="flex items-center gap-3 px-3.5 py-2.5 rounded-2xl <?= $currentPage === 'api_docs.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors'; ?>">
                        <?= getVenuxNavSvg('docs'); ?>
                        <span>مستندات و کتابچه API</span>
                    </a>
                </nav>
            </div>

        </div>

        <!-- پروفایل ادمین در پایین سایدبار -->
        <div class="p-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center justify-between">
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-xl bg-slate-900 text-white font-bold flex items-center justify-center text-xs">
                    <?= htmlspecialchars(mb_substr($currentAdmin['display_name'] ?? $currentAdmin['username'], 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                </div>
                <div>
                    <span class="text-xs font-bold block leading-none text-[var(--text-primary)]"><?= htmlspecialchars($currentAdmin['display_name'] ?? $currentAdmin['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="text-[9px] text-[var(--text-muted)] font-mono"><?= htmlspecialchars(strtoupper($currentAdmin['role']), ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
            
            <!-- دکمه تک‌آیکونی تغییر تم بدون متن -->
            <button type="button" class="btn-theme-toggle w-8 h-8 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-xs hover:scale-105 active:scale-95 transition-transform" title="تغییر تم" aria-label="تغییر تم">
                <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
            </button>
        </div>
    </aside>

    <!-- ===================================================================== -->
    <!-- ۳. فضای کاری اصلی (Main Workspace & Topbar)                            -->
    <!-- ===================================================================== -->
    <div class="flex-1 flex flex-col min-w-0">
        
        <!-- تاپ‌بار مدرن و شیشه‌ای -->
        <header class="sticky top-0 z-20 border-b border-[var(--border-subtle)] bg-[var(--bg-card)] apple-glass px-4 sm:px-8 py-3.5 flex items-center justify-between gap-4">
            
            <!-- سمت راست: دکمه همبرگری موبایل و عنوان صفحه -->
            <div class="flex items-center gap-3">
                <button type="button" id="btnSidebarToggle" aria-expanded="false" aria-controls="sideDrawer" class="lg:hidden w-10 h-10 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center justify-center text-[var(--text-primary)] shrink-0 shadow-sm hover:scale-105 active:scale-95 transition-transform" aria-label="باز کردن منو">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"></path></svg>
                </button>
                <div>
                    <h1 class="text-base sm:text-lg font-black text-[var(--text-primary)] leading-tight"><?= htmlspecialchars($pageTitle ?? 'پنل مدیریت مرکزی', ENT_QUOTES, 'UTF-8'); ?></h1>
                    <span class="text-[11px] text-[var(--text-muted)] hidden sm:block">سامانه مدیریت اکوسیستم متمرکز ونوکس سرور</span>
                </div>
            </div>

            <!-- سمت چپ: اکشن‌ها، تغییر تم و دکمه خروج -->
            <div class="flex items-center gap-2 sm:gap-3">
                
                <!-- پایش وضعیت بلادرنگ -->
                <?php if ($canManageSettings): ?>
                <a href="health.php" class="px-3 py-1 rounded-full bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-600 font-bold text-xs hidden md:flex items-center gap-1.5 transition-colors" title="مشاهده وضعیت سلامت زیرساخت و سرور">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span>سیستم پایدار</span>
                </a>
                <?php endif; ?>

                <!-- دکمه تک‌آیکونی تغییر تم -->
                <button type="button" class="btn-theme-toggle w-10 h-10 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center justify-center text-[var(--text-primary)] shadow-sm hover:scale-105 active:scale-95 transition-transform" title="تغییر تم" aria-label="تغییر تم">
                    <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
                </button>

                <!-- نشان نقش مدیر -->
                <div class="hidden sm:flex items-center gap-2 px-3 py-1.5 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[var(--accent-vivid-soft)] text-[var(--accent-vivid)] font-mono">
                        <?= htmlspecialchars(strtoupper($currentAdmin['role']), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <span class="font-bold text-[var(--text-primary)]"><?= htmlspecialchars($currentAdmin['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                </div>

                <!-- خروج -->
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= $csrfToken; ?>">
                    <button type="submit" aria-label="خروج از پنل" class="px-3 py-2 rounded-2xl border border-red-500/20 bg-red-500/10 text-red-500 hover:bg-red-500 hover:text-white text-xs font-bold transition-colors flex items-center gap-1.5">
                        <?= getVenuxNavSvg('logout'); ?>
                        <span class="hidden sm:inline">خروج</span>
                    </button>
                </form>
            </div>

        </header>

        <!-- کانتینر محتوای صفحات -->
        <main id="main-content" tabindex="-1" class="flex-1 p-4 sm:p-8 space-y-6 max-w-7xl w-full mx-auto">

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
