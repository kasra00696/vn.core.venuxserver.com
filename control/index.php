<?php
define('VENUX_CORE', true);
$pageTitle = 'داشبورد';
require_once __DIR__ . '/layout_header.php';
require_once __DIR__ . '/data_status.php';
require_once __DIR__ . '/../includes/operations.php';
require_once __DIR__ . '/../includes/display.php';

$canViewUsers = hasAdminPermission('users.view');
$canViewFinance = hasAdminPermission('finance.view');
$invoiceReviewCount = $canViewFinance ? readControlData('invoice-review', static fn() => (int)$pdo->query("
    SELECT COUNT(*) FROM invoices i WHERE " . coreInvoiceFilter('review'))->fetchColumn()) : null;
$smsAttentionCount = $showSms ? readControlData('sms-review', static fn() => (int)$pdo->query("
    SELECT COUNT(*) FROM sms_logs WHERE status IN ('failed','undelivered')
    AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn()) : null;
$workerHealthy = $canManageSettings ? readControlData('worker-status', static fn() => (bool)$pdo->query(
    "SELECT outcome='ok' AND started_at>NOW()-INTERVAL 15 MINUTE AND release_id=" .
    $pdo->quote(coreReleaseId()) . " FROM core_operation_runs ORDER BY id DESC LIMIT 1"
)->fetchColumn()) : true;

$totalUsers = $canViewUsers ? readControlData('users', static fn() => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn()) : null;
$activeSessions = $canViewUsers ? readControlData('user-activity', static fn() =>
    (int)$pdo->query("SELECT COUNT(*) FROM user_browser_sessions WHERE expires_at > NOW()")->fetchColumn()) : null;
$walletBalance = $canViewFinance ? readControlData('wallet-balance', static fn() =>
    (int)$pdo->query("SELECT COALESCE(SUM(balance_irr), 0) FROM wallets")->fetchColumn()) : null;
$receipts = $canViewFinance ? readControlData('invoice-chart', static fn() =>
    array_column(coreWeeklyReceipts($pdo), null, 'day_date')) : null;
$dailyReceipts = [];
if ($receipts !== null) {
    $today = new DateTimeImmutable('today');
    for ($offset = 0; $offset < 7; $offset++) {
        $day = $today->modify("-$offset days")->format('Y-m-d');
        $dailyReceipts[$day] = $receipts[$day] ?? [];
    }
}

$dashboardMetrics = [];
if ($canViewUsers) {
    $dashboardMetrics[] = ['کاربران ثبت‌شده', 'users', controlMetric($totalUsers, 'users'), 'users.php'];
    $dashboardMetrics[] = ['نشست‌های فعال مرورگر', 'key', controlMetric($activeSessions, 'user-activity'), null];
}
if ($canViewFinance) {
    $dashboardMetrics[] = [
        'ماندهٔ کیف پول‌ها',
        'finance',
        $walletBalance === null ? controlMetric(null, 'wallet-balance') : coreToman($walletBalance),
        'finance.php',
    ];
}

$attentionItems = [];
if ($canViewFinance) {
    $attentionItems[] = ['فاکتورهای نیازمند بررسی', 'invoices', 'invoices.php?status=review', $invoiceReviewCount, 'invoice-review'];
}
if ($showSms) {
    $attentionItems[] = ['خطاهای پیامک در ۲۴ ساعت اخیر', 'sms', 'sms.php?status=failed', $smsAttentionCount, 'sms-review'];
}
?>

<?php if ($dashboardMetrics): ?>
    <section aria-labelledby="dashboard-overview">
        <h2 id="dashboard-overview" class="mb-3 text-lg font-extrabold">نمای کلی</h2>
        <ul class="vn-dashboard-metrics">
            <?php foreach ($dashboardMetrics as [$label, $icon, $value, $url]): ?>
                <?php $tag = $url === null ? 'div' : 'a'; ?>
                <li>
                    <<?= $tag ?> <?= $url === null ? '' : 'href="' . $url . '"' ?> class="vn-dashboard-metric h-full rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-sm font-bold text-[var(--text-secondary)]"><?= $label ?></span>
                            <span class="vn-dashboard-icon" aria-hidden="true"><?= getVenuxNavSvg($icon) ?></span>
                        </div>
                        <div class="mt-2 break-words text-xl font-black sm:text-2xl"><bdi><?= $value ?></bdi></div>
                    </<?= $tag ?>>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if ($attentionItems || !$workerHealthy || $canViewFinance): ?>
<div class="grid items-start gap-4 <?= $canViewFinance ? 'xl:grid-cols-2' : '' ?>">
    <?php if ($attentionItems || !$workerHealthy): ?>
        <section class="min-w-0 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5" aria-labelledby="dashboard-attention">
            <h2 id="dashboard-attention" class="mb-2 text-base font-extrabold">نیازمند رسیدگی</h2>
            <ul class="divide-y divide-[var(--border-subtle)]">
                <?php foreach ($attentionItems as [$label, $icon, $url, $count, $source]): ?>
                    <li>
                        <a href="<?= $url ?>" class="vn-dashboard-task">
                            <span class="vn-dashboard-icon" aria-hidden="true"><?= getVenuxNavSvg($icon) ?></span>
                            <span><?= $label ?></span>
                            <bdi class="vn-dashboard-count <?= $count > 0 ? 'vn-warning' : '' ?>"><?= controlMetric($count, $source) ?></bdi>
                        </a>
                    </li>
                <?php endforeach; ?>
                <?php if (!$workerHealthy): ?>
                    <li>
                        <a href="health.php" class="vn-dashboard-task">
                            <span class="vn-dashboard-icon vn-warning" aria-hidden="true"><?= getVenuxNavSvg('health') ?></span>
                            <span>بررسی پردازش‌های پس‌زمینه</span>
                        </a>
                    </li>
                <?php endif; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($canViewFinance): ?>
        <section class="min-w-0 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5" aria-labelledby="dashboard-receipts">
            <div class="flex items-center justify-between gap-2">
                <h2 id="dashboard-receipts" class="text-base font-extrabold">وصولی درگاه در ۷ روز اخیر</h2>
                <span class="vn-dashboard-icon" aria-hidden="true"><?= getVenuxNavSvg('finance') ?></span>
            </div>
            <div class="my-3 break-words text-xl font-black sm:text-2xl">
                <bdi><?= $receipts === null ? controlMetric(null, 'invoice-chart') : coreToman((int)array_sum(array_column($dailyReceipts, 'sum_irr'))) ?></bdi>
            </div>
            <?php if ($receipts !== null): ?>
                <details class="border-t border-[var(--border-subtle)] pt-2">
                    <summary class="cursor-pointer rounded-lg py-2 text-sm font-bold text-[var(--vn-action)]">جزئیات وصولی</summary>
                    <dl class="vn-breakdown">
                        <?php foreach (['orders' => 'خرید مستقیم', 'topups' => 'شارژ کیف پول', 'legacy' => 'فاکتورهای قدیمی'] as $kind => $label): ?>
                            <div>
                                <dt><?= $label ?></dt>
                                <dd><bdi><?= coreToman((int)array_sum(array_column($dailyReceipts, $kind))) ?></bdi></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                    <table class="w-full text-start text-xs">
                        <caption class="sr-only">وصولی روزانهٔ درگاه</caption>
                        <thead>
                            <tr>
                                <th scope="col" class="py-2 text-start">تاریخ</th>
                                <th scope="col" class="py-2 text-start">مبلغ</th>
                                <th scope="col" class="py-2 text-start">فاکتورها</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--border-subtle)]">
                            <?php foreach ($dailyReceipts as $day => $receipt): ?>
                                <tr>
                                    <th scope="row" class="py-2 text-start"><time datetime="<?= $day ?>" dir="ltr"><?= $day ?></time></th>
                                    <td class="py-2"><bdi><?= coreToman((int)($receipt['sum_irr'] ?? 0)) ?></bdi></td>
                                    <td class="py-2"><bdi><?= (int)($receipt['cnt'] ?? 0) ?></bdi></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$dashboardMetrics): ?>
    <section class="vn-panel" aria-labelledby="dashboard-links">
        <h2 id="dashboard-links">دسترسی سریع</h2>
        <div class="vn-grid">
            <a href="account_security.php">امنیت حساب مدیر</a>
            <a href="api_docs.php">مستندات API</a>
        </div>
    </section>
<?php endif; ?>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
