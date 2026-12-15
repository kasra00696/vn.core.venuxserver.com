<?php
/**
 * Venux Core - Module: Auth UI (Registration View)
 * پوسته بصری ثبت‌نام کاربران در اکوسیستم ونوکس
 * Venux Universal Design System v2.6 Compliance
 */

if (!defined('VENUX_CORE')) {
    exit;
}

require __DIR__ . '/../../../includes/public_theme.php';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= $themeClass; ?>" data-theme="<?= $savedThemeCookie; ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ثبت‌نام در اکوسیستم ونوکس | Venux Core</title>

    <script src="/assets/js/app.js"></script>

    <link rel="stylesheet" href="/assets/css/tailwind.css">
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="/assets/css/core-ui.css">
</head>
<body data-theme="<?= $savedThemeCookie; ?>" class="bg-[var(--bg-base)] text-[var(--text-primary)] min-h-screen flex flex-col justify-between font-sans selection:bg-blue-500/20 transition-colors duration-300 p-4 sm:p-6">

    <!-- نوار هدر باریک -->
    <header class="w-full max-w-5xl mx-auto flex items-center justify-between py-4">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-gradient-to-tr from-blue-600 to-cyan-500 flex items-center justify-center text-white shadow-lg shadow-blue-500/20 font-black text-lg">
                V
            </div>
            <div>
                <span class="text-sm font-black tracking-wide text-slate-800 dark:text-slate-100 block">VENUX CORE</span>
                <span class="text-[10px] text-slate-500 dark:text-slate-400 font-mono">Unified User Hub</span>
            </div>
        </div>

        <!-- دکمه تک‌آیکونه تغییر تم بدون متن -->
        <button type="button" class="btn-theme-toggle w-10 h-10 rounded-2xl bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 flex items-center justify-center text-base hover:scale-105 active:scale-95 transition shadow-sm" title="تغییر تم" aria-label="تغییر تم">
            <?= getVenuxThemeToggleSvg($isDarkTheme); ?>
        </button>
    </header>

    <!-- کانتینر مرکزی -->
    <main class="w-full flex items-center justify-center py-8">
        <div class="w-full max-w-md bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 sm:p-10 shadow-2xl relative overflow-hidden">
            
            <div class="absolute top-0 right-0 left-0 h-1 bg-gradient-to-r from-blue-600 via-cyan-400 to-indigo-600"></div>

            <?php if ($resultData): ?>
                <!-- نتیجه موفقیت ثبت‌نام -->
                <div class="text-center">
                    <div class="w-16 h-16 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-500 flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                    </div>

                    <h1 class="text-xl font-black text-slate-900 dark:text-slate-50">خوش آمدید، <?= htmlspecialchars($resultData['user']['display_name'] ?: $resultData['user']['username']); ?>!</h1>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">حساب کاربری شما با موفقیت در اکوسیستم یکپارچه ونوکس ایجاد گردید.</p>

                    <div class="my-6 p-4 rounded-2xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 text-xs text-right space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-slate-400">نام کاربری:</span>
                            <b class="text-slate-800 dark:text-slate-100 font-mono">@<?= htmlspecialchars($resultData['user']['username']); ?></b>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-slate-400">نام نمایشی:</span>
                            <span class="text-slate-800 dark:text-slate-200"><?= htmlspecialchars($resultData['user']['display_name']); ?></span>
                        </div>
                        <div class="flex items-center justify-between">
                            <span class="text-slate-400">شناسه سیستمی:</span>
                            <span class="font-mono text-blue-600 dark:text-cyan-400 font-bold">#<?= $resultData['user']['id']; ?></span>
                        </div>
                    </div>

                    <a href="user_login.php<?= htmlspecialchars($accountQuery, ENT_QUOTES, 'UTF-8'); ?>" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition">
                        <?= $continueToWallet ? 'ورود و ادامهٔ شارژ' : 'ورود به حساب کاربری' ?>
                    </a>
                </div>

            <?php else: ?>

                <!-- هدر فرم ثبت‌نام -->
                <div class="text-center mb-8">
                    <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-[11px] font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 mb-3">
                        <span class="w-1.5 h-1.5 rounded-full bg-blue-500 animate-pulse"></span>
                        <span>VENUX ECOSYSTEM v2.6</span>
                    </div>
                    <h1 class="text-xl sm:text-2xl font-black text-slate-900 dark:text-slate-50 tracking-tight">ثبت‌نام کاربر جدید</h1>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">یک حساب واحد برای تمامی سرویس‌ها، مارکت و چنل صوتی</p>
                </div>

                <?php if (!empty($errorMessage)): ?>
                    <div id="account-error" role="alert" class="mb-6 p-4 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-xs flex items-center gap-3">
                        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                <?php endif; ?>

                <form method="POST" action="register.php<?= $continueToWallet ? htmlspecialchars($accountQuery, ENT_QUOTES, 'UTF-8') : '' ?>" class="space-y-4">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if (!empty($redirectUri)): ?>
                        <input type="hidden" name="redirect_uri" value="<?= htmlspecialchars($redirectUri, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="state" value="<?= htmlspecialchars($ssoState, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="code_challenge" value="<?= htmlspecialchars($ssoChallenge, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php endif; ?>

                    <div>
                        <label for="username" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            نام کاربری یکتا (Username) *
                        </label>
                        <input 
                            type="text" 
                            id="username" autocomplete="username" name="username"<?= $errorMessage !== '' ? ' aria-describedby="account-error"' : '' ?>
                            class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition text-left" 
                            dir="ltr"
                            placeholder="amir_gamer" 
                            required 
                            autofocus
                        >
                    </div>

                    <div>
                        <label for="display_name" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">
                            نام و نام خانوادگی
                        </label>
                        <input 
                            type="text" 
                            id="display_name" autocomplete="name" name="display_name"<?= $errorMessage !== '' ? ' aria-describedby="account-error"' : '' ?>
                            class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition" 
                            placeholder="امیرحسین رضایی"
                        >
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="phone" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">شماره موبایل</label>
                            <input 
                                type="text" 
                                id="phone" autocomplete="tel" name="phone"<?= $errorMessage !== '' ? ' aria-describedby="account-error"' : '' ?>
                                class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-3 py-2.5 text-xs font-mono text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition text-left" 
                                dir="ltr"
                                placeholder="0912..."
                            >
                        </div>
                        <div>
                            <label for="email" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">آدرس ایمیل</label>
                            <input 
                                type="email" 
                                id="email" autocomplete="email" name="email"<?= $errorMessage !== '' ? ' aria-describedby="account-error"' : '' ?>
                                class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-3 py-2.5 text-xs font-mono text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 transition text-left" 
                                dir="ltr"
                                placeholder="amir@gmail.com"
                            >
                        </div>
                    </div>

                    <div>
                        <label for="password" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5">رمز عبور *</label>
                        <div class="relative">
                            <input 
                                type="password" 
                                id="password" 
                                autocomplete="new-password" name="password"<?= $errorMessage !== '' ? ' aria-describedby="account-error"' : '' ?>
                                class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700/80 rounded-2xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition pl-14"
                                placeholder="حداقل ۶ کاراکتر" 
                                required
                            >
                            <button type="button" data-toggle-password="password" aria-controls="password" aria-pressed="false" class="password-toggle absolute left-1 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition" aria-label="نمایش رمز عبور">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="w-full inline-flex items-center justify-center gap-2 py-3.5 px-6 rounded-2xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-lg shadow-blue-500/25 active:scale-95 transition mt-2">
                        <span>تکمیل ثبت‌نام و اتصال به سامانه</span>
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
                    </button>
                </form>

                <div class="mt-8 pt-6 border-t border-slate-100 dark:border-slate-800/80 flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                    <div>
                        قبلاً ثبت‌نام کرده‌اید؟ 
                        <a href="user_login.php<?= htmlspecialchars($accountQuery, ENT_QUOTES, 'UTF-8'); ?>" class="font-bold text-blue-600 dark:text-cyan-400 hover:underline">
                            ورود به حساب
                        </a>
                    </div>
                    <div>
                        <a href="forgot_password.php<?= htmlspecialchars($accountQuery, ENT_QUOTES, 'UTF-8'); ?>" class="hover:underline">
                            بازیابی رمز
                        </a>
                    </div>
                </div>

            <?php endif; ?>

        </div>
    </main>

    <!-- فوتر ساده -->
    <footer class="w-full max-w-5xl mx-auto py-4 text-center text-xs text-slate-400">
        &copy; <?= date('Y'); ?> Venux Core Ecosystem &bull; کلیه حقوق محفوظ است.
    </footer>

</body>
</html>
