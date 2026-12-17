<?php
/**
 * Venux Core v2.6 - Central Control Dashboard
 * پیاده‌سازی کامل استانداردهای سیستم طراحی فراگیر ونوکس (Venux Universal Design System v2.6)
 * بدون ایموجی متنی، کارت انحصاری تیتانیوم ابسیدین مالی، نمودار وکتور خطی پویا و بلادرنگ SVG
 */

define('VENUX_CORE', true);
$pageTitle = 'داشبورد مرکزی ونوکس';
require_once __DIR__ . '/layout_header.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/data_status.php';

require_once __DIR__ . '/../includes/operations.php';
require_once __DIR__ . '/../includes/display.php';
$pdo = getDBConnection();
$canViewUsers = hasAdminPermission('users.view');
$canViewFinance = hasAdminPermission('finance.view');
$isSmsEnabled = VenuxModuleManager::isModuleEnabled('sms_kavenegar');
$canViewSmsAttention = $isSmsEnabled && hasAdminPermission('sms.view');
$invoiceReviewCount = $canViewFinance ? readControlData('invoice-review', static fn() => (int)$pdo->query("
    SELECT COUNT(*) FROM invoices i WHERE " . coreInvoiceFilter('review'))->fetchColumn()) : null;
$smsAttentionCount = $canViewSmsAttention ? readControlData('sms-review', static fn() => (int)$pdo->query("
    SELECT COUNT(*) FROM sms_logs WHERE status IN ('failed','undelivered')
    AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn()) : null;

// سنجش بلادرنگ سرعت پاسخ‌دهی دیتابیس
$dbLatencyMs = readControlData('database', static function () use ($pdo) {
    $dbStart = microtime(true);
    $pdo->query('SELECT 1');
    return round((microtime(true) - $dbStart) * 1000, 1);
});

// ============================================================
// ۱. شاخص‌های هسته مرکزی (Venux Core Metrics)
// ============================================================
$totalUsers = $canViewUsers ? readControlData('users', static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn()) : null;
$verifiedUsers = $canViewUsers ? readControlData('verified-users', static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_verified = 1")->fetchColumn()) : null;
$totalWalletBalance = $canViewFinance ? readControlData('wallet-balance', static fn() => (int)$pdo->query("SELECT COALESCE(SUM(balance_irr), 0) FROM wallets")->fetchColumn()) : null;
$totalTransactions = $canViewFinance ? readControlData('wallet-transactions', static fn() => (int)$pdo->query("SELECT COUNT(*) FROM wallet_transactions")->fetchColumn()) : null;

// محاسبه مبالغ به تومان (Iran Toman Standard)
$totalWalletBalanceToman = $totalWalletBalance === null ? null : intdiv($totalWalletBalance, 10);

// آخرین کاربران ثبت‌نام‌شده در هسته
$recentUsers = $canViewUsers ? readControlData('recent-users', static fn() => $pdo->query("
    SELECT u.*, w.balance_irr
    FROM users u
    LEFT JOIN wallets w ON u.id = w.user_id
    ORDER BY u.id DESC
    LIMIT 6
")->fetchAll()) : null;

// آخرین تراکنش‌های دفترکل مالی کیف پول‌ها
$recentTx = $canViewFinance ? readControlData('recent-transactions', static fn() => $pdo->query("
    SELECT t.*, u.username, u.display_name
    FROM wallet_transactions t
    JOIN wallets w ON t.wallet_id = w.id
    JOIN users u ON w.user_id = u.id
    ORDER BY t.id DESC
    LIMIT 6
")->fetchAll()) : null;

// ============================================================
// ۲. وضعیت ماژول‌های اکوسیستم (Module Status & Stats)
// ============================================================
$allModules = VenuxModuleManager::getAvailableModules();
$totalModulesCount = count($allModules);
$activeModulesCount = count(array_filter($allModules, fn($m) => !empty($m['is_enabled'])));

$isPaymentEnabled  = VenuxModuleManager::isModuleEnabled('payment_zarinpal');
$isAuthUiEnabled   = VenuxModuleManager::isModuleEnabled('auth_ui');
$isPwdResetEnabled = VenuxModuleManager::isModuleEnabled('password_reset');

// آمار ماژول پرداخت زرین‌پال
$invPaid = $canViewFinance && $isPaymentEnabled ? readControlData('paid-invoices', static fn() =>
    (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'paid'")->fetchColumn()) : null;
$smsSent = $isSmsEnabled && hasAdminPermission('sms.view') ? readControlData('sent-sms', static fn() =>
    (int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE status IN ('sent', 'delivered')")->fetchColumn()) : null;
$pwdResetSuccess = $isPwdResetEnabled && $canManageSettings ? readControlData('used-password-resets', static fn() =>
    (int)$pdo->query("SELECT COUNT(*) FROM password_reset_requests WHERE status = 'used'")->fetchColumn()) : null;
$loginMetrics = $canViewUsers ? readControlData('login-metrics', static fn() => $pdo->query("
    SELECT COUNT(DISTINCT CASE WHEN status='success' THEN user_id END) people,
        COUNT(CASE WHEN status='success' THEN 1 END) successes,
        COUNT(CASE WHEN status='failed' THEN 1 END) failures
    FROM user_activity_logs WHERE action='login' AND created_at>=NOW()-INTERVAL 24 HOUR")->fetch()) : null;
$authLogsCount = $canViewUsers ? readControlData('user-activity', static fn() =>
    (int)$pdo->query("SELECT COUNT(*) FROM user_browser_sessions WHERE expires_at > NOW()")->fetchColumn()) : null;

// ============================================================
// ۳. دریافت آمار واقعی ۷ روز گذشته و ساخت نمودار پویا
// ============================================================
$daysMap = [];
$today = new DateTime('today');
for ($i = 6; $i >= 0; $i--) {
    $d = (clone $today)->modify("-$i days");
    $dKey = $d->format('Y-m-d');
    $daysMap[$dKey] = [
        'date' => $dKey,
        'label' => $d->format('m/d'),
        'day_name' => ['یک‌شنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنج‌شنبه','جمعه','شنبه'][(int)$d->format('w')],
        'amount_toman' => 0,
        'count' => 0
    ];
}

$chartAvailable = $canViewFinance ? readControlData('invoice-chart', static function () use ($pdo, &$daysMap) {
        foreach (coreWeeklyReceipts($pdo) as $row) {
            $d = $row['day_date'];
            if (isset($daysMap[$d])) {
                $daysMap[$d]['amount_toman'] = (int)($row['sum_irr'] / 10);
                $daysMap[$d]['count'] = (int)$row['cnt'];
                foreach (['orders','topups','legacy'] as $kind) $daysMap[$d][$kind] = (int)$row[$kind];
            }
        }
    return true;
}) : null;

// محاسبه مقیاس ارتفاع نمودار
$maxAmountToman = 0;
$sevenDaysSumToman = 0;
foreach ($daysMap as $dItem) {
    $sevenDaysSumToman += $dItem['amount_toman'];
    if ($dItem['amount_toman'] > $maxAmountToman) {
        $maxAmountToman = $dItem['amount_toman'];
    }
}

// ساخت نقاط نمودار وکتور خطی
$svgWidth = 500;
$svgHeight = 110;
$chartPoints = [];
$index = 0;
$stepX = $svgWidth / 6;

foreach ($daysMap as $dItem) {
    $x = round($index * $stepX, 1);
    if ($maxAmountToman > 0) {
        $ratio = $dItem['amount_toman'] / $maxAmountToman;
        $y = round($svgHeight - ($ratio * 80) - 15, 1);
    } else {
        $y = $svgHeight - 15;
    }
    $chartPoints[] = [
        'x'      => $x,
        'y'      => $y,
        'amount' => $dItem['amount_toman'],
        'count'  => $dItem['count'],
        'label'  => $dItem['label'],
        'day'    => $dItem['day_name']
    ];
    $index++;
}

// تولید مسیر هموار کِرو (Smooth Bezier Curve)
$pathLine = "M " . $chartPoints[0]['x'] . " " . $chartPoints[0]['y'];
for ($p = 1; $p < count($chartPoints); $p++) {
    $prev = $chartPoints[$p - 1];
    $curr = $chartPoints[$p];
    $cpX = ($prev['x'] + $curr['x']) / 2;
    $pathLine .= " C {$cpX} {$prev['y']}, {$cpX} {$curr['y']}, {$curr['x']} {$curr['y']}";
}
$pathArea = $pathLine . " L {$svgWidth} {$svgHeight} L 0 {$svgHeight} Z";
?>

<!-- هدر بخش داشبورد مرکزی -->
<div class="pb-4 border-b border-[var(--border-subtle)]">
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">نمای کلی عملکرد اکوسیستم</h2>
        <p class="text-xs text-[var(--text-secondary)]">تراز نقدینگی، فعالیت کاربران، و پایش ماژول‌های اکوسیستم متمرکز ونوکس</p>
</div>

<?php if ($canViewFinance || $canViewSmsAttention): ?>
<section class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 space-y-3" aria-labelledby="dashboard-attention">
    <h2 id="dashboard-attention" class="font-bold">نیازمند رسیدگی</h2>
    <div class="grid gap-3 <?= $canViewFinance && $canViewSmsAttention ? 'sm:grid-cols-2' : '' ?>">
        <?php if ($canViewFinance): ?>
            <a href="invoices.php?status=review" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-4 py-3 hover:border-[var(--accent-vivid)]">
                <span class="flex items-center gap-2 text-sm font-semibold"><?= getVenuxNavSvg('invoices'); ?> فاکتورهای نیازمند بررسی</span>
                <strong class="vn-warning text-lg"><bdi><?= controlMetric($invoiceReviewCount, 'invoice-review') ?></bdi></strong>
            </a>
        <?php endif; ?>
        <?php if ($canViewSmsAttention): ?>
            <a href="sms.php?status=failed" class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-4 py-3 hover:border-[var(--accent-vivid)]">
                <span class="flex items-center gap-2 text-sm font-semibold"><?= getVenuxNavSvg('sms'); ?> خطای ارسال یا تحویل پیامک در ۲۴ ساعت</span>
                <strong class="vn-warning text-lg"><bdi><?= controlMetric($smsAttentionCount, 'sms-review') ?></bdi></strong>
            </a>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<!-- ردیف بالا: وضعیت زیرساخت + ترند درآمدی واقعی و نمودار وکتور خطی SVG -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-6">

<?php if ($canManageSettings): ?>
    <!-- کارت وضعیت هسته و سلامت سرور (جایگزین المان‌های نمایشی) -->
    <div class="lg:col-span-4 p-6 sm:p-7 rounded-3xl bg-[var(--gold-gradient)] text-[var(--gold-text)] flex flex-col justify-between shadow-lg relative overflow-hidden border border-amber-300/30">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2">
                <span class="w-7 h-7 rounded-xl bg-black/10 flex items-center justify-center">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                </span>
                <span class="text-xs font-bold font-mono">زیرساخت ونوکس</span>
            </div>
            <span class="text-[10px] px-2.5 py-0.5 rounded-full bg-black/10 font-bold font-mono"><?= htmlspecialchars(substr(coreReleaseId(),0,8)) ?></span>
        </div>

        <div class="my-3 space-y-2.5">
            <h2 class="text-xl sm:text-2xl font-black leading-tight">
                وضعیت زیرساخت هسته
            </h2>
            <div class="space-y-2 text-xs opacity-95">
                <div class="flex items-center justify-between py-1 border-b border-black/10">
                    <span class="font-medium">نسخه مفسر PHP:</span>
                    <span class="font-mono font-bold"><?= PHP_VERSION; ?></span>
                </div>
                <div class="flex items-center justify-between py-1 border-b border-black/10">
                    <span class="font-medium">پایگاه داده MySQL:</span>
                    <span class="font-mono font-bold text-emerald-900"><?= $dbLatencyMs === null ? htmlspecialchars(controlDataUnavailable('database')) : $dbLatencyMs . ' ms (متصل)' ?></span>
                </div>
                <div class="flex items-center justify-between py-1">
                    <span class="font-medium">ماژول‌های فعال:</span>
                    <span class="font-bold font-mono"><?= VenuxModuleManager::isStatusAvailable() ? $activeModulesCount . ' از ' . $totalModulesCount . ' سرویس' : 'وضعیت ماژول‌ها در دسترس نیست.' ?></span>
                </div>
            </div>
        </div>

        <div class="pt-4 border-t border-black/10 flex items-center justify-between">
            <?php if ($canManageSettings): ?>
            <a href="health.php" class="px-4 py-2 rounded-xl bg-black/80 hover:bg-black text-white text-xs font-bold transition-colors inline-flex items-center gap-1.5">
                <span>پایش زیرساخت</span>
                <span>←</span>
            </a>
            <?php endif; ?>

        </div>
    </div>

<?php endif; ?>
<?php if ($canViewFinance): ?>
    <!-- ترندهای مالی و نمودار وکتور واقعی بر اساس داده‌های دیتابیس (SVG Line Chart) -->
    <div class="lg:col-span-8 p-6 sm:p-7 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] flex flex-col justify-between shadow-sm">

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-2">
            <div>
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"></path></svg>
                    <span class="text-xs font-bold text-[var(--text-muted)]">وصولی درگاه (۷ روز اخیر)</span>
                </div>
                <div class="flex items-baseline gap-3 mt-1.5">
                    <span class="text-2xl sm:text-3xl font-black text-[var(--text-primary)] font-mono">
                        <?= controlMetric($chartAvailable ? $sevenDaysSumToman : null, 'invoice-chart', ' تومان') ?>
                    </span>
                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-500/10 text-emerald-600 font-mono inline-flex items-center justify-center">
                        کل دریافتی
                    </span>
                </div>
                <div class="vn-breakdown">
                    <?php if ($chartAvailable): foreach (['orders'=>'خرید مستقیم','topups'=>'شارژ','legacy'=>'قدیمی بدون دسته'] as $key=>$label): ?>
                        <span><?= $label ?> <bdi><?= coreToman((int)array_sum(array_column($daysMap,$key))) ?></bdi></span>
                    <?php endforeach; endif; ?>
                </div>
            </div>

            <div class="flex items-center gap-2 text-xs self-start sm:self-auto">
                <?php if ($isPaymentEnabled): ?>
                    <?php if ($canViewFinance): ?>
                    <a href="invoices.php" class="px-3 py-1.5 rounded-xl bg-[var(--accent-vivid)] text-white font-bold hover:opacity-90 transition-opacity">
                        فاکتورها ←
                    </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($chartAvailable): ?>
        <div class="w-full h-36 sm:h-44 relative flex items-end pt-2">
            <svg class="w-full h-full overflow-visible" viewBox="0 0 500 110" fill="none" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="chartGradient" x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stop-color="#2563EB" stop-opacity="0.25"/>
                        <stop offset="100%" stop-color="#2563EB" stop-opacity="0.0"/>
                    </linearGradient>
                </defs>
                <path d="<?= $pathArea; ?>" fill="url(#chartGradient)"/>
                <path d="<?= $pathLine; ?>" stroke="#2563EB" stroke-width="3" stroke-linecap="round" fill="none"/>
                <?php foreach ($chartPoints as $pt): ?>
                    <circle cx="<?= $pt['x']; ?>" cy="<?= $pt['y']; ?>" r="4.5" fill="#2563EB" stroke="#FFFFFF" stroke-width="2">
                        <title><?= $pt['day']; ?> (<?= $pt['label']; ?>): <?= number_format($pt['amount']); ?> تومان (<?= $pt['count']; ?> فاکتور)</title>
                    </circle>
                <?php endforeach; ?>
            </svg>
        </div>

        <!-- برچسب‌های زمانی نمودار -->
        <div class="flex justify-between items-center text-[10px] text-[var(--text-muted)] pt-3 border-t border-[var(--border-subtle)] font-mono">
            <?php foreach ($chartPoints as $pt): ?>
                <span class="text-center" title="<?= $pt['day']; ?>"><?= $pt['label']; ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

    </div>

<?php endif; ?>
</div>

<!-- ============================================================ -->
<!-- ردیف کارت‌های شاخص: کارت اختصاصی تیتانیوم ابسیدین + شاخص‌های آماری -->
<!-- ============================================================ -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">

<?php if ($canViewFinance): ?>
    <!-- ۱. کارت فوق‌امنیتی تیتانیوم ابسیدین کیف پول (The Obsidian Titanium Rule) -->
    <!-- در هر دو تم دارای پس‌زمینه سالید تیره #0C1527 و متن کاملاً سفید #FFFFFF -->
    <div class="p-6 rounded-3xl bg-[#0C1527] text-white flex flex-col justify-between shadow-xl border border-slate-700/50 relative overflow-hidden">
        <div class="absolute -top-10 -left-10 w-28 h-28 bg-blue-500/20 rounded-full blur-2xl pointer-events-none"></div>

        <div>
            <div class="flex items-center justify-between mb-3">
                <span class="text-xs font-semibold text-slate-300">مجموع مانده کیف پول‌ها</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-500/25 text-blue-300 border border-blue-400/30 font-mono inline-flex items-center justify-center">
                    تومان
                </span>
            </div>

            <div class="my-2">
                <span class="text-2xl sm:text-3xl font-black tracking-tight text-white font-mono block">
                    <?= controlMetric($totalWalletBalanceToman, 'wallet-balance', '') ?>
                </span>
                <span class="text-[11px] text-slate-400 mt-1 block">گردش فعال در حساب اعضای اکوسیستم</span>
            </div>
        </div>

        <div class="pt-4 border-t border-slate-700/60 flex items-center justify-between">
            <a href="finance.php" class="text-xs font-bold text-blue-400 hover:text-blue-300 flex items-center gap-1">
                <span>مدیریت لجر مالی</span>
                <span>←</span>
            </a>
            <span class="text-[10px] text-slate-400 font-mono"><?= controlMetric($totalTransactions, 'wallet-transactions', ' تراکنش') ?></span>
        </div>
    </div>

<?php endif; ?>
<?php if ($canViewUsers): ?>
    <!-- ۲. شاخص کاربران سامانه (User Hub) -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">کاربران ثبت‌نام‌شده</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($totalUsers, 'users', '') ?></span>
            <span class="text-xs text-[var(--text-secondary)] block mt-0.5">کاربر در پایگاه داده متمرکز</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] flex items-center justify-between text-[11px]">
            <span class="text-emerald-600 font-bold"><?= controlMetric($verifiedUsers, 'verified-users', ' تأییدشده') ?></span>
            <a href="users.php" class="text-[var(--accent-vivid)] font-bold">مشاهده هاب ←</a>
        </div>
    </div>

    <!-- ۳. شاخص فعالیت نشست‌ها (۲۴ ساعت اخیر) -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">نشست‌های فعال مرورگر</span>
            <span class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($authLogsCount, 'user-activity', '') ?></span>
            <span class="text-xs text-[var(--text-secondary)] block mt-0.5">نشست‌های منقضی‌نشده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] flex items-center justify-between text-[11px]">
            <span>ورودهای ثبت‌شده در ۲۴ ساعت</span>
            <?php if ($loginMetrics): ?>
            <span><?= (int)$loginMetrics['people'] ?> کاربر · <?= (int)$loginMetrics['successes'] ?> موفق · <?= (int)$loginMetrics['failures'] ?> ناموفق</span>
            <?php else: ?><span>—</span><?php endif; ?>
        </div>
    </div>

<?php endif; ?>
    <!-- ۴. وضعیت ماژول‌های فعال اکوسیستم (پویای دیتابیس) -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">ماژول‌های اکوسیستم</span>
            <span class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= VenuxModuleManager::isStatusAvailable() ? $activeModulesCount . ' از ' . $totalModulesCount : '—' ?></span>
            <span class="text-xs text-[var(--text-secondary)] block mt-0.5">سرویس‌های ماژولار فعال</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] flex items-center justify-between text-[11px]">
            <span><?= VenuxModuleManager::isStatusAvailable() ? 'وضعیت هنگام بارگذاری صفحه' : 'وضعیت ماژول‌ها در دسترس نیست.' ?></span>
            <?php if ($canManageSettings): ?>
            <a href="modules.php" class="text-[var(--accent-vivid)] font-bold">مدیریت ماژول‌ها ←</a>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- ============================================================ -->
<!-- جداول آخرین کاربران و تراکنش‌های دفترکل مالی                    -->
<!-- ============================================================ -->
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

    <?php if ($canViewUsers): ?>
    <!-- جدول آخرین کاربران -->
    <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                <h3 class="text-sm font-bold text-[var(--text-primary)]">آخرین کاربران ثبت‌شده در هسته</h3>
            </div>
            <a href="users.php" class="text-xs font-bold text-[var(--accent-vivid)] hover:underline">مشاهده همه ←</a>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead>
                    <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                        <th class="pb-2.5 font-semibold text-right">کاربر</th>
                        <th class="pb-2.5 font-semibold text-center">احراز هویت</th>
                        <th class="pb-2.5 font-semibold text-center">موجودی کیف پول</th>
                        <th class="pb-2.5 font-semibold text-center">وضعیت</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border-subtle)]">
                    <?php if ($recentUsers === null): ?>
                        <tr><td colspan="4" class="py-4 text-xs" role="status"><?= htmlspecialchars(controlDataUnavailable('recent-users')) ?></td></tr>
                    <?php elseif (!$recentUsers): ?>
                        <tr><td colspan="4" class="py-6 text-center text-[var(--text-muted)]">هیچ کاربری ثبت نشده است.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentUsers as $user): ?>
                            <tr>
                                <td class="py-3 text-right align-middle">
                                    <div class="flex items-center gap-2.5">
                                        <div class="w-8 h-8 rounded-xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] font-bold text-xs flex items-center justify-center text-[var(--text-primary)] shrink-0">
                                            <?= mb_substr($user['display_name'] ?: $user['username'], 0, 1, 'UTF-8'); ?>
                                        </div>
                                        <div>
                                            <span class="font-bold text-[var(--text-primary)] block"><?= htmlspecialchars($user['display_name'] ?: $user['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3 text-center align-middle">
                                    <?php if (!empty($user['is_verified'])): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">وریفای‌شده</span>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 inline-flex items-center justify-center">ثبت‌نام عادی</span>
                                    <?php endif; ?>
                                </td>
                                <td class="py-3 text-center align-middle font-mono font-bold text-[var(--text-primary)]">
                                    <?= number_format((int)(($user['balance_irr'] ?? 0) / 10)); ?> <span class="text-[10px] font-normal text-[var(--text-muted)]">تومان</span>
                                </td>
                                <td class="py-3 text-center align-middle">
                                    <?php if ($user['status'] === 'active'): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">فعال</span>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-600 inline-flex items-center justify-center">مسدود</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php endif; ?>
    <?php if ($canViewFinance): ?>
    <!-- جدول آخرین تراکنش‌های مالی لجر -->
    <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                <h3 class="text-sm font-bold text-[var(--text-primary)]">آخرین تراکنش‌های دفترکل مالی (Ledger)</h3>
            </div>
            <a href="finance.php" class="text-xs font-bold text-[var(--accent-vivid)] hover:underline">میز مالی ←</a>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-right text-xs">
                <thead>
                    <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                        <th class="pb-2.5 font-semibold text-right">کاربر / مبدا</th>
                        <th class="pb-2.5 font-semibold text-center">مبلغ</th>
                        <th class="pb-2.5 font-semibold text-center">نوع تراکنش</th>
                        <th class="pb-2.5 font-semibold text-center">زمان</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border-subtle)]">
                    <?php if ($recentTx === null): ?>
                        <tr><td colspan="4" class="py-4 text-xs" role="status"><?= htmlspecialchars(controlDataUnavailable('recent-transactions')) ?></td></tr>
                    <?php elseif (!$recentTx): ?>
                        <tr><td colspan="4" class="py-6 text-center text-[var(--text-muted)]">هیچ تراکنشی ثبت نشده است.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentTx as $tx): ?>
                            <tr>
                                <td class="py-3 text-right align-middle">
                                    <span class="font-bold text-[var(--text-primary)] block">@<?= htmlspecialchars($tx['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono">سرویس: <?= htmlspecialchars($tx['service_source'] ?: 'core'); ?></span>
                                </td>
                                <td class="py-3 text-center align-middle font-mono font-bold">
                                    <?php
                                        $txAmountToman = (int)($tx['amount'] / 10);
                                        if ($tx['amount'] >= 0):
                                    ?>
                                        <span class="text-emerald-600">+<?= number_format($txAmountToman); ?></span>
                                    <?php else: ?>
                                        <span class="text-red-500"><?= number_format($txAmountToman); ?></span>
                                    <?php endif; ?>
                                    <span class="text-[10px] font-normal text-[var(--text-muted)]">تومان</span>
                                </td>
                                <td class="py-3 text-center align-middle">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[var(--bg-surface)] border border-[var(--border-subtle)] text-[var(--text-secondary)] font-mono inline-flex items-center justify-center">
                                        <?= htmlspecialchars($tx['type'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </td>
                                <td class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                    <?= date('Y/m/d H:i', strtotime($tx['created_at'])); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- ============================================================ -->
<!-- بخش ماژول‌های توسعه‌پذیر اکوسیستم ونوکس (Ecosystem Modules)     -->
<!-- ============================================================ -->
<div class="pt-4 border-t border-[var(--border-subtle)]">
    <div class="flex items-center justify-between mb-4">
        <div>
            <h2 class="text-base font-extrabold text-[var(--text-primary)]">ماژول‌ها و درگاه‌های اکوسیستم</h2>
            <p class="text-xs text-[var(--text-muted)]">سرویس‌های ماژولار با قابلیت فعال/غیرفعال‌سازی مستقل بدون وابستگی مخرب به هسته</p>
        </div>
        <?php if ($canManageSettings): ?>
        <a href="modules.php" class="px-3.5 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-bold text-[var(--text-secondary)] hover:text-[var(--text-primary)] transition-colors">
            مدیریت ماژول‌ها ←
        </a>
        <?php endif; ?>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">

        <!-- ماژول پرداخت زرین‌پال -->
        <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $isPaymentEnabled ? 'bg-emerald-500/10 text-emerald-600' : 'bg-red-500/10 text-red-500'; ?> inline-flex items-center justify-center">
                        <?= $isPaymentEnabled ? 'فعال' : 'غیرفعال'; ?>
                    </span>
                </div>
                <h4 class="text-xs font-bold text-[var(--text-primary)]">درگاه پرداخت زرین‌پال</h4>
                <p class="text-[11px] text-[var(--text-secondary)] mt-1 leading-relaxed">وب‌سرویس REST شاپرک، صدور فاکتور ۱۰ دقیقه‌ای و تسویه خودکار کیف پول.</p>
            </div>
            <?php if ($canViewFinance): ?>
            <div class="pt-4 border-t border-[var(--border-subtle)] mt-3 flex items-center justify-between text-xs">
                <span class="text-[10px] text-[var(--text-muted)] font-mono"><?= controlMetric($invPaid, 'paid-invoices', ' فاکتور موفق') ?></span>
                <a href="invoices.php" class="text-[var(--accent-vivid)] font-bold">فاکتورها ←</a>
            </div>
            <?php endif; ?>
        </div>

        <!-- ماژول پیامک کاوه‌نگار -->
        <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $isSmsEnabled ? 'bg-emerald-500/10 text-emerald-600' : 'bg-red-500/10 text-red-500'; ?> inline-flex items-center justify-center">
                        <?= $isSmsEnabled ? 'فعال' : 'غیرفعال'; ?>
                    </span>
                </div>
                <h4 class="text-xs font-bold text-[var(--text-primary)]">پیامک و OTP کاوه‌نگار</h4>
                <p class="text-[11px] text-[var(--text-secondary)] mt-1 leading-relaxed">ارسال الگوهای احراز هویت بدون مسدودی بلک‌لیست و پیامک‌های اطلاع‌رسانی خرید.</p>
            </div>
            <?php if (hasAdminPermission('sms.view')): ?>
            <div class="pt-4 border-t border-[var(--border-subtle)] mt-3 flex items-center justify-between text-xs">
                <span class="text-[10px] text-[var(--text-muted)] font-mono"><?= controlMetric($smsSent, 'sent-sms', ' پیامک ارسال‌شده') ?></span>
                <a href="sms.php" class="text-[var(--accent-vivid)] font-bold">لاگ‌ها ←</a>
            </div>
            <?php endif; ?>
        </div>

        <!-- ماژول بازیابی رمز عبور OTP -->
        <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <span class="w-8 h-8 rounded-xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $isPwdResetEnabled ? 'bg-emerald-500/10 text-emerald-600' : 'bg-red-500/10 text-red-500'; ?> inline-flex items-center justify-center">
                        <?= $isPwdResetEnabled ? 'فعال' : 'غیرفعال'; ?>
                    </span>
                </div>
                <h4 class="text-xs font-bold text-[var(--text-primary)]">بازیابی رمز عبور (OTP)</h4>
                <p class="text-[11px] text-[var(--text-secondary)] mt-1 leading-relaxed">بازیابی دوکاناله با پیامک و جیمیل، مهلت اعتبارسنجی کد و جلوگیری از بروت‌فورس.</p>
            </div>
            <?php if ($canManageSettings): ?>
            <div class="pt-4 border-t border-[var(--border-subtle)] mt-3 flex items-center justify-between text-xs">
                <span class="text-[10px] text-[var(--text-muted)] font-mono"><?= controlMetric($pwdResetSuccess, 'used-password-resets', ' بازنشانی موفق') ?></span>
                <a href="password_reset_settings.php" class="text-[var(--accent-vivid)] font-bold">تنظیمات ←</a>
            </div>
            <?php endif; ?>
        </div>

        <!-- ماژول رابط بصری Auth UI -->
        <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <span class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 flex items-center justify-center">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                    </span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $isAuthUiEnabled ? 'bg-emerald-500/10 text-emerald-600' : 'bg-red-500/10 text-red-500'; ?> inline-flex items-center justify-center">
                        <?= $isAuthUiEnabled ? 'فعال' : 'غیرفعال'; ?>
                    </span>
                </div>
                <h4 class="text-xs font-bold text-[var(--text-primary)]">پوسته بصری ورود و ثبت‌نام</h4>
                <p class="text-[11px] text-[var(--text-secondary)] mt-1 leading-relaxed">رابط کاربری ورود یکپارچه SSO، ثبت‌نام و مدیریت سشن‌ها طبق دیزاین‌سیستم ونوکس.</p>
            </div>
            <div class="pt-4 border-t border-[var(--border-subtle)] mt-3 flex items-center justify-between text-xs">
                <span class="text-[10px] text-[var(--text-muted)]">احراز هویت کاربران</span>
                <?php if ($canViewUsers): ?>
                <a href="users.php" class="text-[var(--accent-vivid)] font-bold">User Hub ←</a>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
