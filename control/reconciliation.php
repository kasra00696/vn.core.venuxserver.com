<?php
define('VENUX_CORE',true);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/reports.php';
require_once __DIR__.'/../includes/display.php';
requireAdminPermission('finance.view');
$pageTitle = 'تطبیق مالی';
$pdo=getDBConnection();
require_once __DIR__.'/data_status.php';
$walletIssues=readControlData('wallet-check',static fn()=>coreBalanceExceptions($pdo));
$paymentIssues=readControlData('posting-check',static fn()=>coreMissingPostings($pdo));
$queue=readControlData('queue-check',static fn()=>coreQueueSummary($pdo));
require __DIR__.'/layout_header.php';
if ($walletIssues===null || $paymentIssues===null || $queue===null) {
    echo '<p role="alert">گزارش تطبیق کامل نشد. برای بررسی خطا به سلامت سیستم مراجعه کنید.</p>';
    require __DIR__.'/layout_footer.php';
    exit;
}
?>
<section class="vn-panel">
    <h2>تطبیق موجودی و دفترکل</h2>
    <p>گزارش فقط خواندنی است. مبنای افتتاحیه از اولین تراکنش برآورد می‌شود. حساب دارای مانده بدون سابقه نیاز به بررسی دارد.</p>
    <div class="vn-grid">
        <a href="invoices.php?status=review">فاکتورهای منقضی در انتظار بررسی <b><?= (int)$queue['pending'] ?></b></a>
        <span>نیازمند رسیدگی دستی <b><?= (int)$queue['manual'] ?></b></span>
        <span>قدیمی‌ترین انقضا <bdi><?= htmlspecialchars($queue['oldest'] ?? '—') ?></bdi></span>
    </div>
</section>
<section class="vn-panel">
    <h2>موجودی‌های نیازمند بررسی</h2>
    <?php if (!$walletIssues): ?><p>مغایرتی پیدا نشد.</p><?php endif; ?>
    <?php foreach (array_slice($walletIssues,0,100) as $issue): ?>
        <div class="vn-row">
            <b>کاربر <?= (int)$issue['user_id'] ?></b>
            <span>مانده <?= coreToman((int)$issue['balance_irr']) ?></span>
            <span>دفترکل <?= $issue['expected']===null?'بدون سابقه':coreToman((int)$issue['expected']) ?></span>
            <span>مسدود <?= coreToman((int)$issue['locked_balance_irr']) ?> · رزرو <?= coreToman((int)$issue['reserved']) ?></span>
        </div>
    <?php endforeach; ?>
</section>
<section class="vn-panel">
    <h2>شارژهای پرداخت‌شده بدون ثبت متناظر</h2>
    <?php if (!$paymentIssues): ?><p>همهٔ شارژهای دسته‌بندی‌شده ثبت متناظر دارند.</p><?php endif; ?>
    <?php foreach (array_slice($paymentIssues,0,100) as $issue): ?>
        <a class="vn-row" href="invoices.php?q=<?= rawurlencode($issue['invoice_num']) ?>"><bdi><?= htmlspecialchars($issue['invoice_num']) ?></bdi><?= coreToman((int)$issue['amount_irr']) ?></a>
    <?php endforeach; ?>
</section>
<?php if (max(count($walletIssues),count($paymentIssues))>100): ?><p>فقط ۱۰۰ مورد نخست هر بخش نمایش داده می‌شود.</p><?php endif; ?>
<?php require __DIR__.'/layout_footer.php'; ?>
