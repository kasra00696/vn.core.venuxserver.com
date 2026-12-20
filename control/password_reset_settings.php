<?php
/**
 * Venux Core - Module Settings: Password Reset & OTP Channels
 * پیکربندی ماژول بازیابی رمز عبور، کانال‌های پیامک و جیمیل، قالب‌های پیام و تست زنده
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
$pageTitle = 'تنظیمات ماژول بازیابی رمز عبور';
$currentPage = 'password_reset_settings.php';

require_once __DIR__ . '/../includes/auth.php';
requireAdminPermission('settings.manage');
require_once __DIR__ . '/layout_header.php';
require_once __DIR__ . '/../core/ModuleManager.php';

if (!VenuxModuleManager::isModuleEnabled('password_reset')) {
    echo '<div class="mb-6 p-5 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-amber-600 dark:text-amber-400 text-sm leading-relaxed flex items-center justify-between">
        <div class="flex items-center gap-3">
            <svg class="w-6 h-6 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <div>
                <b>ماژول بازیابی رمز عبور (password_reset) در حال حاضر غیرفعال است.</b><br>
                سرویس‌های دریافت کد OTP، ارسال پیامک و ایمیل موقتاً متوقف هستند. جهت پیکربندی، ابتدا این ماژول را در بخش مدیریت ماژول‌ها فعال فرمایید.
            </div>
        </div>
        <a href="modules.php" class="px-3.5 py-1.5 rounded-xl text-xs font-bold bg-amber-600 hover:bg-amber-700 text-white transition">مدیریت ماژول‌ها</a>
    </div>';
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

require_once __DIR__ . '/../modules/password_reset/service.php';

$pdo = getDBConnection();

$successMsg = '';
$errorMsg   = '';
$testResult = null;

// پردازش فرم‌ها و تست‌های ماژول
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errorMsg = 'خطای امنیتی CSRF: توکن امنیتی نامعتبر یا منقضی شده است. لطفاً صفحه را تازه‌سازی نمایید.';
    } elseif (isset($_POST['save_settings'])) {
        if (!hasAdminPermission('settings.manage') && ($currentAdmin['role'] ?? '') !== 'super_admin') {
            $errorMsg = 'شما مجوز ویرایش تنظیمات سامانه را ندارید.';
        } else {
            $channelMode   = trim($_POST['default_channel'] ?? 'user_choice');
            $expiryMinutes = max(2, min(30, (int)($_POST['expiry_minutes'] ?? 5)));
            
            // تنظیمات پیامک
            $smsUseLookup   = ($_POST['sms_use_lookup'] ?? '0') === '1' ? '1' : '0';
            $smsLookupTpl   = trim($_POST['sms_lookup_template'] ?? 'verify');
            $smsTemplate    = trim($_POST['sms_template'] ?? '');

            // تنظیمات SMTP و ایمیل
            $smtpHost   = trim($_POST['smtp_host'] ?? 'smtp.gmail.com');
            $smtpPort   = trim($_POST['smtp_port'] ?? '587');
            $smtpCrypto = ($_POST['smtp_crypto'] ?? '') === 'ssl' ? 'ssl' : 'tls';
            $smtpUser   = trim($_POST['smtp_user'] ?? '');
            $smtpPass   = trim($_POST['smtp_pass'] ?? '');
            $fromEmail  = trim($_POST['from_email'] ?? '');
            $fromName   = trim($_POST['from_name'] ?? '');
            $emailSubj  = trim($_POST['email_subject'] ?? '');
            $emailTpl   = trim($_POST['email_template'] ?? '');

            $settings = [
                'password_reset_default_channel' => $channelMode,
                'password_reset_expiry_minutes' => (string)$expiryMinutes,
                'password_reset_sms_use_lookup' => $smsUseLookup,
                'password_reset_sms_lookup_template' => $smsLookupTpl,
                'password_reset_sms_template' => $smsTemplate,
                'password_reset_smtp_host' => $smtpHost,
                'password_reset_smtp_port' => $smtpPort,
                'password_reset_smtp_crypto' => $smtpCrypto,
                'password_reset_smtp_user' => $smtpUser,
                'password_reset_from_email' => $fromEmail,
                'password_reset_from_name' => $fromName,
                'password_reset_email_subject' => $emailSubj,
                'password_reset_email_template' => $emailTpl,
            ];
            if ($smtpPass !== '') {
                $settings['password_reset_smtp_pass'] = $smtpPass;
            }
            if (saveSystemSettings($pdo, $settings)) {
                $successMsg = 'تنظیمات ماژول بازیابی رمز عبور و قالب‌های ارسال ذخیره شدند.';
            } else {
                $errorMsg = 'ذخیره تنظیمات بازیابی رمز عبور انجام نشد.';
            }
        }
    } elseif (isset($_POST['test_email_btn'])) {
        $testTo = trim($_POST['test_email_target'] ?? '');
        if (empty($testTo) || !filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = 'لطفاً یک آدرس ایمیل معتبر برای دریافت پیام تست وارد کنید.';
        } else {
            $dummyUser = [
                'id'           => 0,
                'username'     => 'admin_tester',
                'display_name' => 'مدیر محترم ونوکس',
                'email'        => $testTo,
                'phone'        => ''
            ];
            $testCode = (string)random_int(100000, 999999);
            $res = sendPasswordResetEmail($pdo, $dummyUser, $testCode, 5);
            $testResult = [
                'type'    => 'email',
                'success' => $res['success'],
                'message' => $res['message']
            ];
        }
    } elseif (isset($_POST['test_sms_btn'])) {
        $testPhone = trim($_POST['test_phone_target'] ?? '');
        if (empty($testPhone)) {
            $errorMsg = 'لطفاً شماره موبایل تست را وارد کنید.';
        } else {
            $dummyUser = [
                'id'           => 0,
                'username'     => 'admin_tester',
                'display_name' => 'مدیر محترم ونوکس',
                'email'        => '',
                'phone'        => $testPhone
            ];
            $testCode = (string)random_int(100000, 999999);
            $res = sendPasswordResetSms($pdo, $dummyUser, $testCode, 5);
            $testResult = [
                'type'    => 'sms',
                'success' => $res['success'],
                'message' => $res['message']
            ];
        }
    }
}

// واکشی مقادیر فعلی تنظیمات
$channelMode    = getSystemSetting($pdo, 'password_reset_default_channel', 'user_choice');
$expiryMinutes  = getSystemSetting($pdo, 'password_reset_expiry_minutes', '5');
$smsUseLookup   = getSystemSetting($pdo, 'password_reset_sms_use_lookup', '1');
$smsLookupTpl   = getSystemSetting($pdo, 'password_reset_sms_lookup_template', 'verify');
$smsTemplate    = getSystemSetting($pdo, 'password_reset_sms_template', "کد بازیابی رمز عبور شما در ونوکس: {code}\nاین کد تا {minutes} دقیقه معتبر است.");

$smtpHost   = getSystemSetting($pdo, 'password_reset_smtp_host', 'smtp.gmail.com');
$smtpPort   = getSystemSetting($pdo, 'password_reset_smtp_port', '587');
$smtpCrypto = getSystemSetting($pdo, 'password_reset_smtp_crypto', 'tls');
$smtpUser   = getSystemSetting($pdo, 'password_reset_smtp_user', '');
$smtpPass   = getSystemSetting($pdo, 'password_reset_smtp_pass', '');
$fromEmail  = getSystemSetting($pdo, 'password_reset_from_email', $smtpUser ?: 'noreply@venuxserver.com');
$fromName   = getSystemSetting($pdo, 'password_reset_from_name', 'امنیت اکوسیستم ونوکس');
$emailSubj  = getSystemSetting($pdo, 'password_reset_email_subject', 'کد بازیابی رمز عبور حساب ونوکس');

$defaultEmailTpl = '<div dir="rtl" style="font-family: Tahoma, Segoe UI, sans-serif; background-color: #0f172a; padding: 30px; color: #f8fafc; border-radius: 12px; max-width: 540px; margin: 0 auto; border: 1px solid #1e293b;">
    <div style="text-align: center; margin-bottom: 24px;">
        <div style="display: inline-block; background: #38bdf8; color: #0f172a; font-weight: 900; font-size: 18px; padding: 8px 18px; border-radius: 8px; letter-spacing: 1px;">VENUX CORE</div>
        <h2 style="color: #ffffff; margin-top: 14px; font-size: 20px;">درخواست بازیابی رمز عبور</h2>
    </div>
    <p style="font-size: 14px; line-height: 1.8; color: #94a3b8;">
        سلام <b>{display_name}</b> گرامی،<br>
        درخواستی برای تغییر و بازیابی رمز عبور حساب کاربری شما (<code>{username}</code>) در سامانه <b>{company_name}</b> ثبت شده است.
    </p>
    <div style="background: #1e293b; border: 2px dashed #38bdf8; border-radius: 10px; padding: 20px; text-align: center; margin: 24px 0;">
        <div style="font-size: 12px; color: #94a3b8; margin-bottom: 8px;">کد اعتبارسنجی یک‌بارمصرف شما (OTP):</div>
        <div style="font-size: 32px; font-weight: 900; letter-spacing: 8px; color: #38bdf8; font-family: monospace; direction: ltr;">{code}</div>
        <div style="font-size: 11px; color: #f59e0b; margin-top: 8px;">این کد تا {minutes} دقیقه دیگر معتبر است.</div>
    </div>
    <p style="font-size: 12px; color: #64748b; line-height: 1.7; border-top: 1px solid #1e293b; padding-top: 16px;">
        اگر این درخواست توسط شما ثبت نشده است، لطفاً این پیام را نادیده بگیرید. رمز عبور شما بدون وارد کردن این کد تغییر نخواهد کرد.
    </p>
</div>';

$emailTemplate = getSystemSetting($pdo, 'password_reset_email_template', $defaultEmailTpl);
?>

<?php if ($successMsg): ?>
    <div class="mb-6 p-4 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-sm flex items-center gap-3">
        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
        <span><?= htmlspecialchars($successMsg); ?></span>
    </div>
<?php endif; ?>

<?php if ($errorMsg): ?>
    <div class="mb-6 p-4 rounded-xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-sm flex items-center gap-3">
        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
        <span><?= htmlspecialchars($errorMsg); ?></span>
    </div>
<?php endif; ?>

<?php if ($testResult): ?>
    <div class="mb-6 p-4 rounded-xl <?= $testResult['success'] ? 'bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400' : 'bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400'; ?> text-sm flex items-center gap-3">
        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <?php if ($testResult['success']): ?>
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
            <?php else: ?>
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
            <?php endif; ?>
        </svg>
        <span><b>نتیجه تست <?= $testResult['type'] === 'email' ? 'ایمیل/جیمیل' : 'پیامک'; ?>:</b> <?= htmlspecialchars($testResult['message']); ?></span>
    </div>
<?php endif; ?>

<form method="POST" action="password_reset_settings.php">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="save_settings" value="1">

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">

        <!-- ستون ۱: کانال‌ها و تنظیمات پیامک -->
        <div class="space-y-6">

            <!-- کارت شیوه ارائه و اعتبار کد -->
            <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
                <div class="flex items-center gap-3 pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
                    <div class="w-9 h-9 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">کانال‌های فعال و طول عمر کد OTP</h3>
                        <p class="text-xs text-slate-400">شیوه انتخاب روش احراز هویت و زمان انقضا</p>
                    </div>
                </div>

                <div class="space-y-4">
                    <div>
                        <label for="default_channel" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">کانال مجاز جهت ارسال کد به کاربر:</label>
                        <select id="default_channel" name="default_channel" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition">
                            <option value="user_choice" <?= $channelMode === 'user_choice' ? 'selected' : ''; ?>>
                                انتخابی توسط کاربر (امکان انتخاب بین پیامک یا ایمیل در فرم)
                            </option>
                            <option value="sms" <?= $channelMode === 'sms' ? 'selected' : ''; ?>>
                                فقط پیامک کاوه‌نگار (SMS Only)
                            </option>
                            <option value="email" <?= $channelMode === 'email' ? 'selected' : ''; ?>>
                                فقط جیمیل / ایمیل (Gmail/SMTP Only)
                            </option>
                        </select>
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            در حالت «انتخابی»، کاربر در صفحه بازیابی رمز می‌تواند بین دریافت پیامک یا ایمیل سوییچ کند.
                        </span>
                    </div>

                    <div>
                        <label for="expiry_minutes" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">مدت زمان اعتبار کد تایید (دقیقه):</label>
                        <input type="number" id="expiry_minutes" name="expiry_minutes" class="w-32 bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition" value="<?= htmlspecialchars($expiryMinutes); ?>" min="2" max="30">
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            پیش‌فرض استاندارد: ۵ دقیقه (کدهای تایید پس از این مدت منقضی می‌شوند)
                        </span>
                    </div>
                </div>
            </div>

            <!-- کارت قالب و تنظیمات پیامک کاوه‌نگار -->
            <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
                <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/></svg>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">قالب و تنظیمات پیامک</h3>
                            <p class="text-xs text-slate-400">ماژول sms_kavenegar</p>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-purple-500/10 text-purple-600 dark:text-purple-400 border border-purple-500/20">
                        Kavenegar
                    </span>
                </div>

                <div class="space-y-4">
                    <label class="flex items-start gap-3 p-3 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 cursor-pointer">
                        <input type="checkbox" name="sms_use_lookup" value="1" <?= $smsUseLookup === '1' ? 'checked' : ''; ?> class="mt-0.5 accent-blue-600">
                        <div>
                            <span class="block text-xs font-bold text-slate-800 dark:text-slate-200">استفاده از اعتبارسنجی سریع کاوه‌نگار (Lookup OTP)</span>
                            <span class="text-[11px] text-slate-400 block mt-0.5">ارسال زیر ۵ ثانیه و عبور تضمینی از بلک‌لیست تبلیغاتی مخابرات</span>
                        </div>
                    </label>

                    <div>
                        <label for="sms_lookup_template" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">نام الگوی تایید کاوه‌نگار (OTP Template):</label>
                        <input type="text" id="sms_lookup_template" name="sms_lookup_template" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-2.5 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($smsLookupTpl); ?>" placeholder="مثال: verify">
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            نام پترنی که در پنل کاوه‌نگار تعریف نموده‌اید و متغیر <code>%token</code> در آن کد است.
                        </span>
                    </div>

                    <div>
                        <label for="sms_template" class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">قالب متن پیامک ساده (برای خطوط اختصاصی یا فال‌بک):</label>
                        <textarea id="sms_template" name="sms_template" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl p-3 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition" rows="3"><?= htmlspecialchars($smsTemplate); ?></textarea>
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            متغیرهای مجاز: <code>{code}</code> (کد ۶ رقمی)، <code>{minutes}</code> (مدت اعتبار)، <code>{username}</code>، <code>{company_name}</code>
                        </span>
                    </div>
                </div>
            </div>

        </div>

        <!-- ستون ۲: تنظیمات ایمیل و سرور SMTP -->
        <div class="space-y-6">

            <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
                <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-xl bg-cyan-500/10 text-cyan-500 flex items-center justify-center">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">پیکربندی ارسال ایمیل و سرور SMTP</h3>
                            <p class="text-xs text-slate-400">Google / Custom SMTP Service</p>
                        </div>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 border border-cyan-500/20">
                        SMTP Mailer
                    </span>
                </div>

                <div class="space-y-4">
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <div class="col-span-2">
                            <label for="smtp_host" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">هاست SMTP:</label>
                            <input type="text" id="smtp_host" name="smtp_host" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($smtpHost); ?>" placeholder="smtp.gmail.com">
                        </div>
                        <div>
                            <label for="smtp_port" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">پورت:</label>
                            <input type="number" id="smtp_port" name="smtp_port" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($smtpPort); ?>" placeholder="587">
                        </div>
                        <div>
                            <label for="smtp_crypto" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">رمزنگاری:</label>
                            <select id="smtp_crypto" name="smtp_crypto" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition">
                                <option value="tls" <?= $smtpCrypto === 'tls' ? 'selected' : ''; ?>>TLS</option>
                                <option value="ssl" <?= $smtpCrypto === 'ssl' ? 'selected' : ''; ?>>SSL</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="smtp_user" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">نام‌کاربری SMTP / جیمیل:</label>
                            <input type="text" id="smtp_user" name="smtp_user" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($smtpUser); ?>" placeholder="account@gmail.com">
                        </div>
                        <div>
                            <label for="smtp_pass" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">رمز عبور / App Password:</label>
                            <input type="password" id="smtp_pass" name="smtp_pass" autocomplete="new-password" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" placeholder="<?= $smtpPass !== '' ? 'برای حفظ رمز فعلی خالی بگذارید' : 'رمز برنامه ۱۶ رقمی'; ?>">
                        </div>
                    </div>

                    <div class="p-3 rounded-xl bg-blue-500/5 dark:bg-blue-500/10 border border-blue-500/20 text-[11px] text-slate-500 dark:text-slate-400 leading-relaxed">
                        <b>راهنمای اتصال به جیمیل:</b> برای ارسال از طریق جیمیل، در اکانت گوگل تایید دو مرحله‌ای (2-Step Verification) را فعال کرده و سپس از بخش App Passwords یک رمز برنامه ۱۶ رقمی بسازید.
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="from_name" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">نام نمایشی فرستنده:</label>
                            <input type="text" id="from_name" name="from_name" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition" value="<?= htmlspecialchars($fromName); ?>">
                        </div>
                        <div>
                            <label for="from_email" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">ایمیل نمایشی فرستنده:</label>
                            <input type="email" id="from_email" name="from_email" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($fromEmail); ?>">
                        </div>
                    </div>

                    <div>
                        <label for="email_subject" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">موضوع ایمیل ارسالی (Subject):</label>
                        <input type="text" id="email_subject" name="email_subject" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition" value="<?= htmlspecialchars($emailSubj); ?>">
                    </div>

                    <div>
                        <label for="email_template" class="block text-xs text-slate-500 dark:text-slate-400 mb-1">قالب HTML بدنه ایمیل بازیابی:</label>
                        <textarea id="email_template" name="email_template" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl p-3 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" rows="5"><?= htmlspecialchars($emailTemplate); ?></textarea>
                        <span class="text-[11px] text-slate-400 mt-1 block">
                            متغیرها: <code>{code}</code>, <code>{username}</code>, <code>{display_name}</code>, <code>{company_name}</code>, <code>{minutes}</code>
                        </span>
                    </div>
                </div>
            </div>

        </div>

    </div>

    <!-- دکمه ذخیره اصلی -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-4 shadow-sm mb-6 flex items-center justify-between">
        <span class="text-xs text-slate-500 dark:text-slate-400">
            پس از ذخیره، تنظیمات بلافاصله روی ماژول بازیابی رمز اعمال خواهند شد.
        </span>
        <button type="submit" class="px-6 py-2.5 rounded-xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-sm transition">
            ذخیره تنظیمات ماژول
        </button>
    </div>

</form>

<!-- کارت تست زنده ارسال پیامک و ایمیل -->
<div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm mb-8">
    <div class="flex items-center gap-3 pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
        <div class="w-9 h-9 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
        </div>
        <div>
            <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">تست زنده ارسال کد اعتبارسنجی OTP</h3>
            <p class="text-xs text-slate-400">ارسال کد آزمایشی به شماره تماس یا ایمیل دلخواه</p>
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
        <!-- تست ایمیل -->
        <form method="POST" action="password_reset_settings.php" class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <h4 class="text-xs font-bold text-slate-800 dark:text-slate-200 mb-1">تست ارسال ایمیل / SMTP</h4>
            <p class="text-[11px] text-slate-400 mb-3">یک آدرس ایمیل وارد کنید تا پیام آزمایشی ارسال شود.</p>
            <div class="flex gap-2">
                <input type="email" name="test_email_target" aria-label="ایمیل گیرنده" class="flex-1 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" placeholder="test@gmail.com" required>
                <button type="submit" name="test_email_btn" value="1" class="px-3.5 py-2 rounded-xl text-xs font-bold bg-slate-200 dark:bg-slate-700 hover:bg-slate-300 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 transition">
                    ارسال ایمیل
                </button>
            </div>
        </form>

        <!-- تست پیامک -->
        <form method="POST" action="password_reset_settings.php" class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <h4 class="text-xs font-bold text-slate-800 dark:text-slate-200 mb-1">تست ارسال پیامک کاوه‌نگار</h4>
            <p class="text-[11px] text-slate-400 mb-3">شماره موبایل گیرنده را وارد نمایید.</p>
            <div class="flex gap-2">
                <input type="text" name="test_phone_target" aria-label="شماره موبایل گیرنده" class="flex-1 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-xs font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" placeholder="0912..." required>
                <button type="submit" name="test_sms_btn" value="1" class="px-3.5 py-2 rounded-xl text-xs font-bold bg-slate-200 dark:bg-slate-700 hover:bg-slate-300 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 transition">
                    ارسال پیامک
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
