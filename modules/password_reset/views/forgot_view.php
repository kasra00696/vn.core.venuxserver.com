<?php
/**
 * Venux Core - Module: Password Reset Multi-Step View
 * پوسته کاربری چندمرحله‌ای بازیابی رمز عبور با اعتبارسنجی OTP و انتخاب کانال پیامک / ایمیل
 * Venux Universal Design System v2.6 Compliance
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../../../includes/client_auth.php';

$companyName = getSystemSetting($pdo, 'company_name', 'اکوسیستم یکپارچه ونوکس');
$configChannel = getSystemSetting($pdo, 'password_reset_default_channel', 'user_choice');
$isSmsEnabled = VenuxModuleManager::isModuleEnabled('sms_kavenegar');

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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>بازیابی رمز عبور | <?= htmlspecialchars($companyName); ?></title>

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
    <style>
        .step-container { display: none; }
        .step-container.active { display: block; animation: fadeIn 0.25s ease-out; }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to { opacity: 1; transform: translateY(0); }
        }
    </style>
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex flex-col justify-between font-sans selection:bg-blue-500/20 transition-colors duration-300 p-4 sm:p-6">

    <!-- نوار هدر باریک -->
    <header class="w-full max-w-5xl mx-auto flex items-center justify-between py-4">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-blue-600 to-cyan-500 flex items-center justify-center text-white shadow-lg shadow-blue-500/20 font-black text-lg">
                V
            </div>
            <div>
                <span class="text-sm font-black tracking-wide text-slate-800 dark:text-slate-100 block">VENUX SECURITY</span>
                <span class="text-[10px] text-slate-500 dark:text-slate-400 font-mono">Account Recovery Hub</span>
            </div>
        </div>

        <!-- دکمه تک‌آیکونه تغییر تم بدون متن -->
        <button type="button" class="btn-theme-toggle w-10 h-10 rounded-2xl bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 flex items-center justify-center text-base hover:scale-105 active:scale-95 transition shadow-sm" title="تغییر تم" aria-label="Toggle Theme">
            <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
        </button>
    </header>

    <!-- کانتینر مرکزی چندمرحله‌ای -->
    <main class="w-full flex items-center justify-center py-8">
        <div class="w-full max-w-md bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 sm:p-10 shadow-2xl relative overflow-hidden">
            
            <div class="absolute top-0 right-0 left-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-indigo-600"></div>

            <div class="text-center mb-6">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-[11px] font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 mb-3">
                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                    <span>VENUX RECOVERY</span>
                </div>
                <h1 class="text-xl sm:text-2xl font-black text-slate-900 dark:text-slate-50 tracking-tight" id="pageMainTitle">بازیابی رمز عبور</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5" id="pageSubTitle">کد یک‌بارمصرف تایید را دریافت و رمز عبور جدید را ثبت فرمایید</p>
            </div>

            <!-- باکس اعلان پیام خطا یا موفقیت -->
            <div id="alertBox" class="hidden mb-6 p-4 rounded-2xl text-xs flex items-center gap-3">
                <div id="alertIcon"></div>
                <span id="alertMsg"></span>
            </div>

            <!-- ========================================== -->
            <!-- گام ۱: وارد کردن شناسه کاربری و انتخاب کانال -->
            <!-- ========================================== -->
            <div class="step-container active" id="step1">
                <form id="formStep1" onsubmit="handleRequestOtp(event)" class="space-y-4">
                    
                    <?php if ($configChannel === 'user_choice'): ?>
                        <div>
                            <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">روش دریافت کد تایید (OTP):</label>
                            <div class="grid grid-cols-2 gap-3">
                                <button type="button" class="p-3 rounded-2xl border text-xs font-bold transition flex items-center justify-center gap-2 <?= $isSmsEnabled ? 'border-blue-500 bg-blue-500/10 text-blue-600 dark:text-cyan-400' : 'border-slate-200 dark:border-slate-800 text-slate-500'; ?>" id="tabSms" onclick="selectChannel('sms')">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                                    پیامک (کاوه‌نگار)
                                </button>
                                <button type="button" class="p-3 rounded-2xl border text-xs font-bold transition flex items-center justify-center gap-2 <?= !$isSmsEnabled ? 'border-blue-500 bg-blue-500/10 text-blue-600 dark:text-cyan-400' : 'border-slate-200 dark:border-slate-800 text-slate-500'; ?>" id="tabEmail" onclick="selectChannel('email')">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                                    ایمیل / جیمیل
                                </button>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div>
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5" id="identifierLabel">
                            <?php if ($configChannel === 'sms'): ?>
                                شماره موبایل یا نام کاربری حساب
                            <?php elseif ($configChannel === 'email'): ?>
                                آدرس ایمیل یا نام کاربری حساب
                            <?php else: ?>
                                نام کاربری، شماره موبایل یا ایمیل
                            <?php endif; ?>
                        </label>
                        <input 
                            type="text" 
                            id="identifierInput" 
                            class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-3 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition" 
                            placeholder="مثال: amir_gamer یا 0912..." 
                            required 
                            autofocus
                        >
                    </div>

                    <button type="submit" id="btnSubmitStep1" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition mt-2">
                        <span>ارسال کد تایید یک‌بارمصرف</span>
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </button>
                </form>

                <div class="mt-6 pt-4 border-t border-slate-100 dark:border-slate-800/80 text-center text-xs text-slate-500 dark:text-slate-400">
                    رمز عبور را به یاد دارید؟ 
                    <a href="user_login.php<?= htmlspecialchars($ssoQuery, ENT_QUOTES, 'UTF-8'); ?>" class="font-bold text-blue-600 dark:text-cyan-400 hover:underline">
                        ورود به حساب
                    </a>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- گام ۲: وارد کردن کد اعتبارسنجی ۶ رقمی (OTP) -->
            <!-- ========================================== -->
            <div class="step-container" id="step2">
                <div class="p-3.5 rounded-2xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 text-center mb-5">
                    <span class="text-xs text-slate-400 block mb-1">کد ۶ رقمی به مقصد زیر ارسال شد:</span>
                    <b class="text-sm font-mono text-blue-600 dark:text-cyan-400 tracking-wider" dir="ltr" id="maskedDestinationText">...</b>
                </div>

                <form id="formStep2" onsubmit="handleVerifyOtp(event)" class="space-y-5">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 text-center mb-3">
                            کد ۶ رقمی را وارد فرمایید:
                        </label>
                        <div class="flex items-center justify-center gap-2" dir="ltr">
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp1" autofocus>
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp2">
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp3">
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp4">
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp5">
                            <input type="text" maxlength="1" class="w-11 h-13 text-center text-lg font-black font-mono rounded-xl bg-slate-50 dark:bg-slate-800/60 border-2 border-slate-200 dark:border-slate-700 text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition py-2.5" id="otp6">
                        </div>
                    </div>

                    <button type="submit" id="btnSubmitStep2" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition">
                        <span>تایید و ادامه</span>
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </button>
                </form>

                <div class="flex items-center justify-between mt-5 text-xs text-slate-500 dark:text-slate-400">
                    <span id="timerContainer">
                        اعتبار کد: <b id="countdownTimer" class="font-mono text-blue-600 dark:text-cyan-400">05:00</b>
                    </span>
                    <button type="button" id="btnResendOtp" onclick="handleResendOtp()" class="hidden font-bold text-blue-600 dark:text-cyan-400 hover:underline">
                        ارسال مجدد کد
                    </button>
                    <a href="javascript:void(0)" onclick="goToStep(1)" class="hover:underline">
                        تغییر شماره / ایمیل
                    </a>
                </div>
            </div>

            <!-- ========================================== -->
            <!-- گام ۳: وارد کردن رمز عبور جدید -->
            <!-- ========================================== -->
            <div class="step-container" id="step3">
                <form id="formStep3" onsubmit="handleCompleteReset(event)" class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">رمز عبور جدید</label>
                        <div class="relative">
                            <input 
                                type="password" 
                                id="newPassword" 
                                class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition pl-10" 
                                placeholder="حداقل ۶ کاراکتر" 
                                required 
                                minlength="6"
                            >
                            <button type="button" onclick="togglePassVisibility('newPassword', this)" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">تکرار رمز عبور جدید</label>
                        <div class="relative">
                            <input 
                                type="password" 
                                id="confirmPassword" 
                                class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition pl-10" 
                                placeholder="تکرار رمز عبور" 
                                required 
                                minlength="6"
                            >
                            <button type="button" onclick="togglePassVisibility('confirmPassword', this)" class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" id="btnSubmitStep3" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition mt-2">
                        <span>ثبت رمز عبور جدید و پایان</span>
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    </button>
                </form>
            </div>

            <!-- ========================================== -->
            <!-- گام ۴: پیام موفقیت و دکمه ورود -->
            <!-- ========================================== -->
            <div class="step-container text-center" id="step4">
                <div class="w-16 h-16 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-500 flex items-center justify-center mx-auto mb-4">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                </div>
                <h3 class="text-lg font-black text-slate-800 dark:text-slate-100 mb-2">
                    رمز عبور با موفقیت تغییر یافت!
                </h3>
                <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-6">
                    رمز عبور حساب کاربری شما با موفقیت به‌روزرسانی شد. اکنون می‌توانید با رمز جدید وارد شوید.
                </p>

                <a href="user_login.php<?= htmlspecialchars($ssoQuery, ENT_QUOTES, 'UTF-8'); ?>" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 transition">
                    ورود به حساب کاربری
                </a>
            </div>

        </div>
    </main>

    <!-- فوتر ساده -->
    <footer class="w-full max-w-5xl mx-auto py-4 text-center text-xs text-slate-400">
        &copy; <?= date('Y'); ?> <?= htmlspecialchars($companyName); ?> &bull; بازیابی امن رمز عبور
    </footer>

    <script>
        let currentChannel = '<?= ($configChannel === "email") ? "email" : "sms"; ?>';
        let currentRequestId = 0;
        let currentResetToken = '';
        let timerInterval = null;

        function selectChannel(ch) {
            currentChannel = ch;
            const tabSms = document.getElementById('tabSms');
            const tabEmail = document.getElementById('tabEmail');
            if (ch === 'sms') {
                tabSms?.classList.add('border-blue-500', 'bg-blue-500/10', 'text-blue-600', 'dark:text-cyan-400');
                tabSms?.classList.remove('border-slate-200', 'dark:border-slate-800', 'text-slate-500');
                tabEmail?.classList.remove('border-blue-500', 'bg-blue-500/10', 'text-blue-600', 'dark:text-cyan-400');
                tabEmail?.classList.add('border-slate-200', 'dark:border-slate-800', 'text-slate-500');
            } else {
                tabEmail?.classList.add('border-blue-500', 'bg-blue-500/10', 'text-blue-600', 'dark:text-cyan-400');
                tabEmail?.classList.remove('border-slate-200', 'dark:border-slate-800', 'text-slate-500');
                tabSms?.classList.remove('border-blue-500', 'bg-blue-500/10', 'text-blue-600', 'dark:text-cyan-400');
                tabSms?.classList.add('border-slate-200', 'dark:border-slate-800', 'text-slate-500');
            }
        }

        function showAlert(msg, isSuccess = false) {
            const box = document.getElementById('alertBox');
            const icon = document.getElementById('alertIcon');
            const text = document.getElementById('alertMsg');
            box.classList.remove('hidden');
            if (isSuccess) {
                box.className = 'mb-6 p-4 rounded-2xl text-xs flex items-center gap-3 bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400';
                icon.innerHTML = '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>';
            } else {
                box.className = 'mb-6 p-4 rounded-2xl text-xs flex items-center gap-3 bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400';
                icon.innerHTML = '<svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>';
            }
            text.textContent = msg;
        }

        function hideAlert() {
            document.getElementById('alertBox').classList.add('hidden');
        }

        function goToStep(stepNum) {
            hideAlert();
            document.querySelectorAll('.step-container').forEach(el => el.classList.remove('active'));
            document.getElementById('step' + stepNum).classList.add('active');

            const title = document.getElementById('pageMainTitle');
            const sub = document.getElementById('pageSubTitle');

            if (stepNum === 1) {
                title.textContent = 'بازیابی رمز عبور';
                sub.textContent = 'کد یک‌بارمصرف تایید را دریافت و رمز عبور جدید را ثبت فرمایید';
            } else if (stepNum === 2) {
                title.textContent = 'اعتبارسنجی کد ارسالی';
                sub.textContent = 'کد ۶ رقمی دریافت شده را در کادرهای زیر وارد نمایید';
                setTimeout(() => document.getElementById('otp1').focus(), 100);
            } else if (stepNum === 3) {
                title.textContent = 'تعیین کلمه عبور جدید';
                sub.textContent = 'لطفاً یک رمز عبور قوی و مطمئن وارد نمایید';
            } else if (stepNum === 4) {
                title.textContent = 'تغییر رمز موفقیت‌آمیز';
                sub.textContent = 'رمز عبور شما با موفقیت در هسته ونوکس ثبت شد';
            }
        }

        function handleRequestOtp(e, resend = false) {
            e?.preventDefault();
            const identifier = document.getElementById('identifierInput').value.trim();
            const btn = document.getElementById('btnSubmitStep1');
            const resendBtn = document.getElementById('btnResendOtp');
            if (btn.disabled) return;

            if (!identifier) {
                showAlert('لطفاً مشخصات حساب خود را وارد فرمایید.');
                return;
            }

            btn.disabled = true;
            resendBtn.disabled = true;
            btn.innerHTML = 'در حال ارسال کد...';
            hideAlert();

            fetch('forgot_password.php?format=json', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'request_otp',
                    identifier: identifier,
                    channel: currentChannel
                })
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = '<span>ارسال کد تایید یک‌بارمصرف</span><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>';

                if (data.success) {
                    currentRequestId = data.request_id;
                    otpInputs.forEach(input => { input.value = ''; });
                    document.getElementById('maskedDestinationText').textContent = data.masked_destination;
                    startTimer(data.expires_in_seconds || 300);
                    goToStep(2);
                } else {
                    showAlert(data.message || 'خطا در ثبت درخواست');
                }
            })
            .catch(() => {
                btn.disabled = false;
                btn.innerHTML = 'ارسال کد تایید یک‌بارمصرف';
                showAlert('خطا در برقراری ارتباط با سرور.');
            })
            .finally(() => {
                resendBtn.disabled = false;
                if (resend && !resendBtn.classList.contains('hidden')) resendBtn.focus();
            });
        }

        const otpInputs = [
            document.getElementById('otp1'),
            document.getElementById('otp2'),
            document.getElementById('otp3'),
            document.getElementById('otp4'),
            document.getElementById('otp5'),
            document.getElementById('otp6')
        ];

        function normalizeOtpDigits(value) {
            return value
                .replace(/[۰-۹]/g, digit => String(digit.charCodeAt(0) - 0x06F0))
                .replace(/[٠-٩]/g, digit => String(digit.charCodeAt(0) - 0x0660));
        }

        otpInputs.forEach((input, index) => {
            input.addEventListener('input', () => {
                input.value = normalizeOtpDigits(input.value).replace(/[^0-9]/g, '').slice(0, 1);
                if (input.value.length === 1 && index < 5) {
                    otpInputs[index + 1].focus();
                }
            });

            input.addEventListener('keydown', (e) => {
                if (e.key === 'Backspace' && !input.value && index > 0) {
                    otpInputs[index - 1].focus();
                }
            });

            input.addEventListener('paste', (e) => {
                e.preventDefault();
                const pasteData = normalizeOtpDigits(e.clipboardData?.getData('text') || '').trim();
                if (/^\d{6}$/.test(pasteData)) {
                    for (let i = 0; i < 6; i++) {
                        otpInputs[i].value = pasteData[i];
                    }
                    otpInputs[5].focus();
                }
            });
        });

        function handleVerifyOtp(e) {
            e.preventDefault();
            const code = otpInputs.map(i => i.value).join('').trim();
            const btn = document.getElementById('btnSubmitStep2');

            if (!/^\d{6}$/.test(code)) {
                showAlert('لطفاً کد ۶ رقمی کامل را وارد فرمایید.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = 'در حال بررسی...';
            hideAlert();

            fetch('forgot_password.php?format=json', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'verify_otp',
                    request_id: currentRequestId,
                    code: code
                })
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = '<span>تایید و ادامه</span><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>';

                if (data.success) {
                    currentResetToken = data.reset_token;
                    clearInterval(timerInterval);
                    goToStep(3);
                } else {
                    showAlert(data.message || 'کد واردشده اشتباه است.');
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = 'تایید و ادامه';
                showAlert('خطا در اعتبارسنجی کد.');
            });
        }

        function handleCompleteReset(e) {
            e.preventDefault();
            const p1 = document.getElementById('newPassword').value;
            const p2 = document.getElementById('confirmPassword').value;
            const btn = document.getElementById('btnSubmitStep3');

            if (p1.length < 6) {
                showAlert('رمز عبور باید حداقل ۶ کاراکتر باشد.');
                return;
            }

            if (p1 !== p2) {
                showAlert('رمز عبور جدید و تکرار آن یکسان نیستند.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = 'در حال ذخیره رمز...';
            hideAlert();

            fetch('forgot_password.php?format=json', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: new URLSearchParams({
                    action: 'complete_reset',
                    reset_token: currentResetToken,
                    new_password: p1
                })
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = '<span>ثبت رمز عبور جدید و پایان</span><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>';

                if (data.success) {
                    goToStep(4);
                } else {
                    showAlert(data.message || 'خطا در ثبت رمز عبور.');
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = 'ثبت رمز عبور جدید و پایان';
                showAlert('خطا در ذخیره رمز عبور.');
            });
        }

        function handleResendOtp() {
            handleRequestOtp(null, true);
        }

        function startTimer(durationSeconds) {
            clearInterval(timerInterval);
            const deadline = Date.now() + durationSeconds * 1000;
            const display = document.getElementById('countdownTimer');
            const resendBtn = document.getElementById('btnResendOtp');
            const timerContainer = document.getElementById('timerContainer');

            resendBtn.classList.add('hidden');
            timerContainer.classList.remove('hidden');

            const tick = () => {
                const timer = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
                const minutes = String(Math.floor(timer / 60)).padStart(2, '0');
                const seconds = String(timer % 60).padStart(2, '0');
                display.textContent = `${minutes}:${seconds}`;

                if (timer === 0) {
                    clearInterval(timerInterval);
                    timerContainer.classList.add('hidden');
                    resendBtn.classList.remove('hidden');
                }
            };
            timerInterval = setInterval(tick, 1000);
            tick();
        }

        function togglePassVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            input.type = (input.type === 'password') ? 'text' : 'password';
        }
    </script>
    <script src="assets/js/app.js"></script>
</body>
</html>
