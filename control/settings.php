<?php
/**
 * Venux Core - System & ZarinPal Settings Management
 * پیکربندی کد مرچنت زرین‌پال، حالت درگاه زنده شاپرک / سندباکس و اطلاعات عمومی هسته
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
$pageTitle = 'تنظیمات درگاه زرین‌پال و سیستم';
$currentPage = 'settings.php';

require_once __DIR__ . '/layout_header.php';
require_once __DIR__ . '/../core/ModuleManager.php';

if (!VenuxModuleManager::isModuleEnabled('payment_zarinpal')) {
    echo '<div class="mb-6 p-5 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-amber-600 dark:text-amber-400 text-sm leading-relaxed flex items-center justify-between">
        <div class="flex items-center gap-3">
            <svg class="w-6 h-6 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            <div>
                <b>ماژول درگاه پرداخت زرین‌پال در حال حاضر غیرفعال است.</b><br>
                جهت ویرایش مرچنت کد، تغییر حالت سندباکس/لایو و تست وب‌سرویس، ابتدا این ماژول را در بخش مدیریت ماژول‌ها فعال فرمایید.
            </div>
        </div>
        <a href="modules.php" class="px-3.5 py-1.5 rounded-xl text-xs font-bold bg-amber-600 hover:bg-amber-700 text-white transition">مدیریت ماژول‌ها</a>
    </div>';
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

require_once __DIR__ . '/../includes/zarinpal.php';

if (!isset($pdo) || !$pdo) {
    $pdo = getDBConnection();
}

// بررسی دسترسی مدیر
if (!hasAdminPermission('finance.manage') && ($currentAdmin['role'] ?? '') !== 'super_admin') {
    echo '<div class="p-6 rounded-2xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-sm">شما مجوز مدیریت تنظیمات مالی و درگاه را ندارید.</div>';
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

$successMsg = '';
$errorMsg   = '';
$testResult = null;

// ذخیره فرم تنظیمات و تست اتصال
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errorMsg = 'خطای امنیتی CSRF: توکن امنیتی نامعتبر یا منقضی شده است. لطفاً صفحه را تازه‌سازی نمایید.';
    } elseif (isset($_POST['save_settings'])) {
        $merchantId   = trim($_POST['zarinpal_merchant_id'] ?? '');
        $isSandbox    = ($_POST['zarinpal_mode'] ?? 'live') === 'sandbox' ? '1' : '0';
        $companyName  = trim($_POST['company_name'] ?? 'اکوسیستم یکپارچه ونوکس');
        $supportEmail = trim($_POST['support_email'] ?? 'support@venuxserver.com');

        if (saveSystemSettings($pdo, [
            'zarinpal_merchant_id' => $merchantId,
            'zarinpal_sandbox' => $isSandbox,
            'company_name' => $companyName,
            'support_email' => $supportEmail,
        ])) {
            $successMsg = 'تنظیمات درگاه رسمی زرین‌پال و مشخصات سیستم ذخیره شد.';
        } else {
            $errorMsg = 'ذخیره تنظیمات درگاه انجام نشد.';
        }
    } elseif (isset($_POST['test_zarinpal'])) {
        $mId = trim($_POST['test_merchant_id'] ?? '');
        $sb  = ($_POST['test_mode'] ?? 'live') === 'sandbox';

        if (empty($mId)) {
            $testResult = [
                'success' => false,
                'message' => 'ابتدا کد مرچنت ۳۶ کاراکتری زرین‌پال را در فرم روبه‌رو وارد و ذخیره فرمایید.'
            ];
        } else {
            $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https://' : 'http://';
            $testCallback = $protocol . ($_SERVER['HTTP_HOST'] ?? 'core.venuxserver.com') . '/callback_test';
            $res = requestZarinPalPayment($mId, 10000, 'تست ارتباط سیستمی سرور ونوکس با زرین‌پال', $testCallback, $sb);

            if ($res['success']) {
                $testResult = [
                    'success' => true,
                    'message' => 'ارتباط با سرور درگاه زرین‌پال با موفقیت تایید شد! شناسه معتبر پرداخت صادر گردید: ' . $res['authority']
                ];
            } else {
                $testResult = [
                    'success' => false,
                    'message' => $res['message']
                ];
            }
        }
    }
}

// دریافت مقادیر فعلی
$merchantId   = getSystemSetting($pdo, 'zarinpal_merchant_id', '');
$isSandbox    = (getSystemSetting($pdo, 'zarinpal_sandbox', '0') === '1');
$companyName  = getSystemSetting($pdo, 'company_name', 'اکوسیستم یکپارچه ونوکس');
$supportEmail = getSystemSetting($pdo, 'support_email', 'support@venuxserver.com');

try {
    $totalInvoices   = (int)$pdo->query("SELECT COUNT(*) FROM invoices")->fetchColumn();
    $paidInvoices    = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'paid'")->fetchColumn();
    $expiredInvoices = (int)$pdo->query("SELECT COUNT(*) FROM invoices
        WHERE status = 'expired' OR (status = 'pending' AND expires_at <= NOW())")->fetchColumn();
} catch (Throwable $e) {
    $totalInvoices = 0;
    $paidInvoices = 0;
    $expiredInvoices = 0;
}
?>

<?php if ($successMsg): ?>
    <div class="mb-6 p-4 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-sm flex items-center gap-3">
        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
        <span><?= htmlspecialchars($successMsg); ?></span>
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
        <span><b>نتیجه تست زرین‌پال:</b> <?= htmlspecialchars($testResult['message']); ?></span>
    </div>
<?php endif; ?>

<!-- کارت‌های شاخص‌های کلیدی فاکتورها (KPI) -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-5 shadow-sm">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center flex-shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            </div>
            <div>
                <div class="text-xl font-black text-slate-800 dark:text-slate-100"><?= number_format($totalInvoices); ?></div>
                <div class="text-xs text-slate-400">کل فاکتورهای ۱۰ دقیقه‌ای</div>
            </div>
        </div>
    </div>

    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-5 shadow-sm">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-emerald-500/10 text-emerald-500 flex items-center justify-center flex-shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div>
                <div class="text-xl font-black text-slate-800 dark:text-slate-100"><?= number_format($paidInvoices); ?></div>
                <div class="text-xs text-slate-400">فاکتورهای پرداخت‌شده موفق</div>
            </div>
        </div>
    </div>

    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-5 shadow-sm">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-amber-500/10 text-amber-500 flex items-center justify-center flex-shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div>
                <div class="text-xl font-black text-slate-800 dark:text-slate-100"><?= number_format($expiredInvoices); ?></div>
                <div class="text-xs text-slate-400">فاکتورهای منقضی‌شده</div>
            </div>
        </div>
    </div>

    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-5 shadow-sm">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center flex-shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/></svg>
            </div>
            <div>
                <div class="text-sm font-bold text-slate-800 dark:text-slate-100"><?= $isSandbox ? 'محیط آزمایشی Sandbox' : 'درگاه زنده شاپرک (Live)'; ?></div>
                <div class="text-xs text-slate-400">حالت اتصال درگاه پرداخت</div>
            </div>
        </div>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">

    <!-- فرم اصلی پیکربندی درگاه (۲ ستون) -->
    <div class="lg:col-span-2 bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
        <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-6">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </div>
                <div>
                    <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">پیکربندی درگاه پرداخت زرین‌پال</h3>
                    <p class="text-xs text-slate-400">وب‌سرویس رسمی ZarinPal REST API v4</p>
                </div>
            </div>
            <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
                Payment Module
            </span>
        </div>

        <form method="POST" class="space-y-6">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="save_settings" value="1">

            <!-- کد مرچنت -->
            <div>
                <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-2">
                    کد پذیرنده زرین‌پال (Merchant ID) *
                </label>
                <div class="relative">
                    <input 
                        type="text" 
                        name="zarinpal_merchant_id" 
                        class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-3 text-sm font-mono text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 dark:focus:border-cyan-500 transition text-left" 
                        value="<?= htmlspecialchars($merchantId); ?>" 
                        placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" 
                        dir="ltr"
                        required
                    >
                </div>
                <span class="text-[11px] text-slate-400 mt-1.5 block">
                    کد ۳۶ کاراکتری دریافت‌شده از بخش درگاه‌های من در پنل زرین‌پال (my.zarinpal.com).
                </span>
            </div>

            <!-- حالت فعالیت درگاه -->
            <div>
                <label class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-3">حالت فعالیت درگاه پرداخت</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="relative flex items-start gap-3 p-4 rounded-xl border cursor-pointer transition <?= !$isSandbox ? 'border-blue-500 bg-blue-500/5 dark:bg-blue-500/10' : 'border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-800/40'; ?>">
                        <input type="radio" name="zarinpal_mode" value="live" <?= !$isSandbox ? 'checked' : ''; ?> class="mt-1 accent-blue-600">
                        <div>
                            <span class="block text-xs font-bold text-slate-800 dark:text-slate-200 mb-0.5">درگاه زنده شاپرک (Live)</span>
                            <span class="text-[11px] text-slate-400 leading-relaxed block">انتقال واقعی به شاپرک و تسویه حساب بانکی استاندارد</span>
                        </div>
                    </label>

                    <label class="relative flex items-start gap-3 p-4 rounded-xl border cursor-pointer transition <?= $isSandbox ? 'border-blue-500 bg-blue-500/5 dark:bg-blue-500/10' : 'border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-800/40'; ?>">
                        <input type="radio" name="zarinpal_mode" value="sandbox" <?= $isSandbox ? 'checked' : ''; ?> class="mt-1 accent-blue-600">
                        <div>
                            <span class="block text-xs font-bold text-slate-800 dark:text-slate-200 mb-0.5">محیط آزمایشی (Sandbox)</span>
                            <span class="text-[11px] text-slate-400 leading-relaxed block">تست فنی صدور و کال‌بک بدون تراکنش بانکی واقعی</span>
                        </div>
                    </label>
                </div>
            </div>

            <hr class="border-slate-100 dark:border-slate-800 my-6">

            <h4 class="text-xs font-bold text-slate-800 dark:text-slate-200">مشخصات سامانه و پشتیبانی</h4>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs text-slate-500 dark:text-slate-400 mb-2">نام شرکت / اکوسیستم</label>
                    <input type="text" name="company_name" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition" value="<?= htmlspecialchars($companyName); ?>">
                </div>

                <div>
                    <label class="block text-xs text-slate-500 dark:text-slate-400 mb-2">ایمیل پشتیبانی مالی</label>
                    <input type="email" name="support_email" class="w-full bg-slate-50 dark:bg-slate-800/60 border border-slate-200 dark:border-slate-700 rounded-xl px-4 py-2.5 text-xs text-slate-800 dark:text-slate-100 focus:outline-none focus:border-blue-500 transition text-left" dir="ltr" value="<?= htmlspecialchars($supportEmail); ?>">
                </div>
            </div>

            <div class="pt-4 flex justify-end">
                <button type="submit" class="px-6 py-2.5 rounded-xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-sm transition">
                    ذخیره تنظیمات درگاه
                </button>
            </div>
        </form>
    </div>

    <!-- سایدبار تست و مستندات فنی -->
    <div class="space-y-6">

        <!-- کارت تست اتصال آنلاین -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
            <div class="flex items-center gap-3 pb-4 border-b border-slate-100 dark:border-slate-800 mb-4">
                <div class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/></svg>
                </div>
                <div>
                    <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">تست زنده اتصال زرین‌پال</h3>
                    <p class="text-xs text-slate-400">استعلام دسترسی و صدور Authority آزمایشی</p>
                </div>
            </div>

            <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-4">
                ارسال درخواست به سرور زرین‌پال بر اساس کد مرچنت ذخیره‌شده و اطمینان از سلامت وب‌سرویس و دریافت Authority.
            </p>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="test_zarinpal" value="1">
                <input type="hidden" name="test_merchant_id" value="<?= htmlspecialchars($merchantId); ?>">
                <input type="hidden" name="test_mode" value="<?= $isSandbox ? 'sandbox' : 'live'; ?>">
                <button type="submit" class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold bg-purple-600 hover:bg-purple-700 text-white shadow-sm transition">
                    ارسال درخواست تست آنلاین
                </button>
            </form>
        </div>

        <!-- کارت مشخصات فنی درگاه -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
            <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100 pb-3 border-b border-slate-100 dark:border-slate-800 mb-4">
                مستندات و مشخصات فنی
            </h3>

            <div class="text-xs space-y-3 text-slate-600 dark:text-slate-400">
                <div>
                    <span class="text-slate-400 block mb-0.5">پروتکل وب‌سرویس:</span>
                    <b class="text-blue-600 dark:text-blue-400 font-mono">ZarinPal REST API v4</b>
                </div>

                <div>
                    <span class="text-slate-400 block mb-0.5">مدت اعتبار فاکتور:</span>
                    <b class="text-amber-600 dark:text-amber-400 font-bold">دقیقاً ۱۰ دقیقه (مهلت شاپرک)</b>
                </div>

                <div>
                    <span class="text-slate-400 block mb-0.5">مسیر کال‌بک بازگشت:</span>
                    <code class="block p-2 rounded-lg bg-slate-100 dark:bg-slate-800 font-mono text-[11px] text-slate-700 dark:text-slate-300 break-all text-left" dir="ltr">
                        callback_zarinpal.php?invoice=INV-...
                    </code>
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100 dark:border-slate-800 mt-4 space-y-2">
                <a href="invoices.php" class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-medium bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition">
                    مشاهده لیست فاکتورها
                </a>
                <a href="health.php" class="w-full inline-flex items-center justify-center gap-1.5 px-3 py-2 rounded-xl text-xs font-medium bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition">
                    تست شبکه و پینگ زرین‌پال
                </a>
            </div>
        </div>

    </div>

</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
