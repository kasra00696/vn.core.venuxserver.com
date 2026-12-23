<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/invoice_payment.php';
requireAdminPermission('finance.view');

$pageTitle = 'پرونده فاکتور';
$pdo = getDBConnection();
$number = $_GET['invoice'] ?? '';
$number = is_string($number) ? trim($number) : '';
$message = '';
$error = '';
$invoice = null;
$events = [];
$walletEntry = null;
$eventNames = ['issued' => 'صدور فاکتور', 'issuance_started' => 'ثبت درخواست صدور', 'issuance_failed' => 'صدور درگاه انجام نشد', 'settled' => 'ثبت پرداخت در هسته', 'not_confirmed' => 'پرداخت تأیید نشد',
    'gateway_unavailable' => 'پاسخ درگاه در دسترس نبود', 'gateway_review' => 'پاسخ درگاه نیازمند بررسی است',
    'receipt_sms_accepted' => 'رسید برای ارسال پیامک پذیرفته شد', 'receipt_sms_skipped' => 'ارسال پیامک رسید انجام نشد',
    'receipt_sms_failed' => 'ارسال پیامک پس از چند تلاش ناموفق بود'];

try {
    $invoice = $number !== '' ? findInvoice($pdo, $number) : null;
    if (!$invoice) {
        http_response_code(404);
        $error = 'فاکتور پیدا نشد.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hasAdminPermission('finance.manage') || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            http_response_code(403);
            $error = 'مجوز یا توکن درخواست معتبر نیست.';
        } elseif (empty($invoice['authority'])) {
            $error = 'شناسه درگاه برای این فاکتور موجود نیست.';
        } elseif ($invoice['status'] === 'paid' || verifyInvoicePayment($pdo, $invoice)) {
            $message = 'ثبت پرداخت در هسته تأیید شد.';
            $invoice = findInvoice($pdo, $number);
        } else {
            $error = 'درگاه هنوز پرداخت را تأیید نکرده است.';
        }
    }
    if ($invoice) {
        $reviewQuery = $pdo->prepare('SELECT * FROM core_payment_reviews WHERE invoice_id=?');
        $reviewQuery->execute([$invoice['id']]);
        $review = $reviewQuery->fetch();
        $history = $pdo->prepare('SELECT event, detail, created_at FROM invoice_events WHERE invoice_id = ? ORDER BY id DESC LIMIT 50');
        $history->execute([$invoice['id']]);
        $events = $history->fetchAll();
        if ($invoice['payment_kind'] === 'wallet_topup' && $invoice['status'] === 'paid' && $invoice['authority']) {
            $ledger = $pdo->prepare("SELECT t.id, t.amount, t.balance_after FROM wallet_transactions t
                JOIN wallets w ON w.id = t.wallet_id WHERE w.user_id = ? AND t.authority_code = ?
                AND t.type = 'gateway_deposit' ORDER BY t.id DESC LIMIT 1");
            $ledger->execute([$invoice['user_id'], $invoice['authority']]);
            $walletEntry = $ledger->fetch();
        }
    }
} catch (Throwable $e) {
    $incident = bin2hex(random_bytes(8));
    error_log('Invoice detail failure [' . $incident . ']');
    http_response_code(503);
    $error = 'بررسی فاکتور انجام نشد. شناسه پیگیری: ' . $incident;
}

require __DIR__ . '/layout_header.php';
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$statuses = ['pending' => 'در انتظار', 'expired' => 'مهلت شروع پرداخت تمام شده', 'paid' => 'پرداخت‌شده', 'failed' => 'ناموفق', 'canceled' => 'لغوشده'];
$types = ['order' => 'خرید محصول', 'wallet_topup' => 'شارژ کیف پول'];
?>
<div class="max-w-3xl mx-auto space-y-5">
    <a href="invoices.php" class="text-sm text-[var(--accent-vivid)]">بازگشت به فاکتورها</a>
    <h1 class="text-xl font-bold">پرونده فاکتور</h1>
    <?php if ($message): ?><p role="status" class="p-4 rounded-xl bg-emerald-500/10"><?= $escape($message) ?></p><?php endif; ?>
    <?php if ($error): ?><p role="alert" class="p-4 rounded-xl bg-red-500/10"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($invoice): ?>
        <dl class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-6 space-y-4 break-words">
            <div><dt>شماره فاکتور</dt><dd dir="ltr"><?= $escape($invoice['invoice_num']) ?></dd></div>
            <div><dt>نوع پرداخت</dt><dd><?= $types[$invoice['payment_kind']] ?? '—' ?></dd></div>
            <div><dt>وضعیت</dt><dd><?= $escape($statuses[invoiceStatus($invoice)] ?? $invoice['status']) ?></dd></div>
            <?php if (!empty($review)): ?>
            <div><dt>تطبیق خودکار</dt><dd><?= (int)$review['attempts'] ?> تلاش · <?= $escape($review['outcome']) ?>
                <?php if ($invoice['status']==='pending'): ?>
                    · <?= $review['manual'] || strtotime($invoice['expires_at']) < time()-259200 ? 'رسیدگی دستی' : 'بررسی بعدی ' . $escape($review['next_check']) ?>
                <?php endif; ?>
            </dd></div>
            <?php endif; ?>
            <div><dt>مبلغ</dt><dd><?= number_format((int)$invoice['amount_irr']) ?> ریال</dd></div>
            <?php if ($walletEntry): ?>
                <div><dt>تراکنش کیف پول</dt><dd>شمارهٔ <?= (int)$walletEntry['id'] ?> · افزایش <?= number_format((int)$walletEntry['amount']) ?> ریال · موجودی پس از شارژ <?= number_format((int)$walletEntry['balance_after']) ?> ریال</dd></div>
            <?php endif; ?>
            <div><dt>شناسهٔ سفارش سرویس</dt><dd><bdi><?= $escape($invoice['client_order_id'] ?: '—') ?></bdi></dd></div>
            <div><dt>سرویس و شرح</dt><dd><?= $escape($invoice['client_id']) ?> · <?= $escape($invoice['description']) ?></dd></div>
            <div><dt>زمان ایجاد و پرداخت</dt><dd dir="ltr"><?= $escape($invoice['created_at']) ?> · <?= $escape($invoice['paid_at'] ?: '—') ?></dd></div>
            <div><dt>شناسه درگاه و کد پیگیری</dt><dd dir="ltr"><?= $escape($invoice['authority'] ?: '—') ?> · <?= $escape($invoice['payment_ref_id'] ?: '—') ?></dd></div>
            <?php if ($invoice['user_id'] && hasAdminPermission('users.view')): ?><div><dt>مشتری</dt><dd><a class="text-[var(--accent-vivid)]" href="user_detail.php?id=<?= (int)$invoice['user_id'] ?>">مشاهده پرونده کاربر</a></dd></div><?php endif; ?>
        </dl>
        <section class="rounded-2xl border border-[var(--border-subtle)] p-5 space-y-3">
            <h2 class="font-bold">خط زمانی فاکتور</h2>
            <?php if (!$events): ?><p>برای این فاکتور رویداد جداگانه ثبت نشده است.</p><?php endif; ?>
            <ol class="space-y-2">
                <?php foreach ($events as $event): ?>
                    <li><?= $escape($eventNames[$event['event']] ?? $event['event']) ?>
                        <?php if ($event['detail'] !== null): ?> · <bdi><?= $escape($event['detail']) ?></bdi><?php endif; ?>
                        · <bdi><?= $escape($event['created_at']) ?></bdi>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
        <?php if (hasAdminPermission('finance.manage') && $invoice['status'] !== 'paid' && !empty($invoice['authority'])): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <button class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white font-bold" type="submit">بررسی و تطبیق با زرین‌پال</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/layout_footer.php'; ?>
