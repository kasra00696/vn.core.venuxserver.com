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
?>

<?php if ($canViewFinance || $showSms || !$workerHealthy): ?>
    <section class="vn-panel" aria-labelledby="dashboard-attention">
        <h2 id="dashboard-attention">نیازمند رسیدگی</h2>
        <?php if ($canViewFinance): ?>
            <div class="vn-row">
                <a href="invoices.php?status=review">فاکتورهای نیازمند بررسی</a>
                <bdi><?= controlMetric($invoiceReviewCount, 'invoice-review') ?></bdi>
            </div>
        <?php endif; ?>
        <?php if ($showSms): ?>
            <div class="vn-row">
                <a href="sms.php?status=failed">خطاهای ارسال یا تحویل پیامک در ۲۴ ساعت اخیر</a>
                <bdi><?= controlMetric($smsAttentionCount, 'sms-review') ?></bdi>
            </div>
        <?php endif; ?>
        <?php if (!$workerHealthy): ?>
            <div class="vn-row">
                <a href="health.php">بررسی پردازش‌های پس‌زمینه</a>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($canViewUsers || $canViewFinance): ?>
    <section class="vn-panel" aria-labelledby="dashboard-overview">
        <h2 id="dashboard-overview">نمای کلی</h2>
        <div class="vn-grid">
            <?php if ($canViewUsers): ?>
                <a href="users.php">کاربران ثبت‌شده <bdi><?= controlMetric($totalUsers, 'users') ?></bdi></a>
                <span>نشست‌های فعال مرورگر <bdi><?= controlMetric($activeSessions, 'user-activity') ?></bdi></span>
            <?php endif; ?>
            <?php if ($canViewFinance): ?>
                <a href="finance.php">ماندهٔ کیف پول‌ها <bdi><?= controlMetric($walletBalance === null ? null : intdiv($walletBalance, 10), 'wallet-balance', ' تومان') ?></bdi></a>
            <?php endif; ?>
        </div>
        <?php if ($canViewFinance): ?>
            <div class="vn-row">
                <h3 class="font-bold">وصولی درگاه در ۷ روز اخیر</h3>
                <bdi><?= $receipts === null ? controlMetric(null, 'invoice-chart') : coreToman((int)array_sum(array_column($dailyReceipts, 'sum_irr'))) ?></bdi>
            </div>
            <?php if ($receipts !== null): ?>
                <details>
                    <summary class="py-2">جزئیات وصولی</summary>
                    <dl class="vn-breakdown">
                        <?php foreach (['orders' => 'خرید مستقیم', 'topups' => 'شارژ کیف پول', 'legacy' => 'فاکتورهای قدیمی'] as $kind => $label): ?>
                            <div>
                                <dt><?= $label ?></dt>
                                <dd><bdi><?= coreToman((int)array_sum(array_column($dailyReceipts, $kind))) ?></bdi></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                    <table class="w-full text-start">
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
        <?php endif; ?>
    </section>
<?php else: ?>
    <section class="vn-panel" aria-labelledby="dashboard-links">
        <h2 id="dashboard-links">دسترسی سریع</h2>
        <div class="vn-grid">
            <a href="account_security.php">امنیت حساب مدیر</a>
            <a href="api_docs.php">مستندات API</a>
        </div>
    </section>
<?php endif; ?>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
