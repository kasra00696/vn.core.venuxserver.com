<?php
if (!defined('VENUX_CORE')) {
    exit;
}

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$status = $invoice ? invoiceStatus($invoice) : '';
$invoiceStatuses = ['pending' => 'در انتظار', 'paid' => 'پرداخت‌شده', 'expired' => 'مهلت پرداخت پایان یافته', 'failed' => 'ناموفق', 'canceled' => 'لغوشده'];
$transactionTypes = ['deposit'=>'واریز سرویس', 'withdraw'=>'برداشت سرویس', 'service_refund'=>'بازگشت وجه', 'gateway_deposit' => 'شارژ درگاه', 'service_purchase' => 'خرید سرویس', 'manual_deposit' => 'افزایش موجودی', 'manual_withdrawal' => 'کاهش موجودی'];
require __DIR__ . '/../../../includes/public_theme.php';
?>
<!doctype html>
<html lang="fa" dir="rtl" class="<?= $themeClass ?>" data-theme="<?= $savedThemeCookie ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>شارژ کیف پول | ونوکس</title>
    <script src="/assets/js/app.js"></script>
    <link rel="stylesheet" href="/assets/css/style.css">
    <style>
        body.wallet-page { margin: 0; min-height: 100vh; background: var(--bg-base); color: var(--text-primary); }
        .wallet-shell { max-width: 720px; margin-inline: auto; padding: clamp(24px, 7vw, 72px) 20px; }
        .wallet-nav { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
        .wallet-nav-actions { display: flex; align-items: center; gap: 12px; }
        .wallet-theme { display: grid; place-items: center; width: 44px; height: 44px; background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: 12px; cursor: pointer; }
        .wallet-theme svg { width: 20px; height: 20px; }
        .wallet-brand { font-weight: 900; }
        .wallet-nav a, .wallet-panel a:not(.wallet-primary) { color: var(--accent-vivid); text-decoration: underline; text-underline-offset: 4px; }
        .wallet-header { background: var(--titanium-bg); color: var(--titanium-text); padding: clamp(24px, 6vw, 42px); border-radius: 24px 24px 0 0; border-top: 4px solid #38bdf8; }
        .wallet-header h1 { font-size: clamp(1.35rem, 5vw, 2rem); margin: 0 0 14px; }
        .wallet-header p { color: #cbd5e1; margin: 0; }
        .wallet-balance { display: block; font-size: clamp(1.45rem, 6vw, 2.4rem); line-height: 1.45; color: white; margin-top: 4px; overflow-wrap: anywhere; }
        .wallet-panel { background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: 0 0 24px 24px; padding: clamp(22px, 6vw, 42px); }
        .wallet-panel form { display: grid; gap: 14px; }
        .wallet-input { display: flex; align-items: center; gap: 12px; background: var(--bg-surface); border: 1px solid var(--border-subtle); border-radius: 12px; padding-inline: 14px; }
        .wallet-input input { min-width: 0; flex: 1; background: transparent; color: var(--text-primary); border: 0; min-height: 52px; font: inherit; }
        .wallet-page :focus-visible { outline: 3px solid #2563eb; outline-offset: 3px; }
        .wallet-options:not([hidden]) { display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: 8px; }
        .wallet-options button { min-height: 44px; border: 1px solid #9a8b7b; border-radius: 10px; background: transparent; color: inherit; font: inherit; cursor: pointer; }
        .wallet-options button[aria-pressed="true"] { border-color: #2563eb; background: #dce8ff; color: #1748b1; }
        .wallet-hint { color: var(--text-secondary); font-size: .92rem; margin: 0; }
        .wallet-primary { display: inline-flex; align-items: center; justify-content: center; min-height: 48px; padding: 8px 20px; background: #1748b1; border: 0; border-radius: 12px; color: white; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
        .wallet-primary:hover { background: #123b91; }
        .wallet-message { border-radius: 12px; margin: 0 0 18px; padding: 14px; background: #fff0d6; color: #633b12; overflow-wrap: anywhere; }
        .wallet-message[data-paid="true"] { background: #dcfce7; color: #14532d; }
        .wallet-message p { margin: 6px 0; }
        .wallet-history { margin-top: 24px; }
        .wallet-history ul { list-style: none; padding: 0; }
        .wallet-history li { padding: 14px 0; border-top: 1px solid var(--border-subtle); overflow-wrap: anywhere; }
        .wallet-filters { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin-block: 12px; }
        .wallet-filters label { display: grid; gap: 4px; }
        .wallet-filters :is(input, select) { color: var(--text-primary); background: var(--bg-surface); border: 1px solid var(--border-subtle); padding: 8px; border-radius: 8px; }
        .js-wallet-copy { display: inline-flex; height: auto; width: auto; padding: 4px 8px; }
        .js-wallet-copy[hidden] { display: none; }
        .wallet-history small { display: block; color: var(--text-secondary); margin-top: 5px; }
    </style>
    <link rel="stylesheet" href="/assets/css/core-ui.css">
</head>
<body class="wallet-page">
<main class="wallet-shell">
    <nav class="wallet-nav" aria-label="پیمایش کیف پول">
        <span class="wallet-brand">ونوکس</span>
        <div class="wallet-nav-actions">
            <?php if ($user): ?><a href="/account.php">حساب کاربری</a><?php endif; ?>
            <button type="button" class="btn-theme-toggle wallet-theme" aria-label="تغییر تم"><?= getVenuxThemeToggleSvg($isDarkTheme) ?></button>
        </div>
    </nav>
    <header class="wallet-header vn-identity">
        <h1><?= $invoice ? 'رسید و وضعیت شارژ' : 'کیف پول ونوکس' ?></h1>
        <?php if ($user): ?>
            <p>موجودی قابل استفاده</p>
            <?php if ($balance === null): ?><strong class="wallet-balance">موجودی در دسترس نیست</strong><?php else: ?>
            <strong class="wallet-balance"><?= $escape(coreToman($balance)) ?></strong>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($reserved)): ?><p>مبلغ مسدود <?= $escape(coreToman($reserved)) ?></p><?php endif; ?>
    </header>
    <section class="wallet-panel" aria-label="پرداخت و رسید شارژ">
        <?php if ($error !== ''): ?>
            <p class="wallet-message" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>
        <?php if ($invoice): ?>
            <div class="wallet-message" data-paid="<?= $status === 'paid' ? 'true' : 'false' ?>" role="status">
                <?php if ($status === 'paid'): ?>
                    <strong><?= $escape(coreToman((int)$invoice['amount_irr'])) ?> به کیف پول اضافه شد.</strong>
                                        <p>کد پیگیری <bdi><?= $escape((string)$invoice['payment_ref_id']) ?></bdi>
                        <button class="wallet-theme js-wallet-copy" type="button" hidden data-copy="<?= $escape($invoice['payment_ref_id']) ?>">کپی</button>
                    </p>
                    <p>زمان پرداخت <bdi><?= $escape(coreDisplayDate($invoice['paid_at'])) ?></bdi></p>
                <?php elseif ($status === 'pending' && $result === 'failed'): ?>
                    <strong>پرداخت تأیید نشد.</strong>
                    <p><a href="/pay.php?invoice=<?= rawurlencode($number) ?>">تلاش دوباره برای همین فاکتور</a></p>
                <?php elseif ($status === 'pending' || ($status === 'expired' && $result === 'pending')): ?>
                    <?php if ($status === 'pending' && $canPay && !empty($invoice['authority'])): ?>
                        <p><a href="/pay.php?invoice=<?= rawurlencode($number) ?>">ادامهٔ پرداخت همین فاکتور</a></p>
                    <?php endif; ?>
                    <strong>تأیید پرداخت در انتظار بررسی است.</strong>
                    <p><a href="/callback_zarinpal.php?<?= $escape(http_build_query([
                        'invoice' => $number, 'Authority' => $invoice['authority'], 'Status' => 'OK',
                    ])) ?>">بررسی دوباره پرداخت</a></p>
                <?php elseif ($status === 'expired'): ?>
                    <strong>مهلت شروع پرداخت تمام شده است.</strong>
                    <?php if (!empty($invoice['authority'])): ?>
                        <p>اگر پرداختی انجام داده‌اید، وضعیت آن را بررسی کنید.</p>
                        <p><a href="/callback_zarinpal.php?<?= $escape(http_build_query([
                            'invoice' => $number, 'Authority' => $invoice['authority'], 'Status' => 'OK',
                        ])) ?>">بررسی دوباره پرداخت</a></p>
                    <?php endif; ?>
                <?php else: ?>
                    <strong>پرداخت تأیید نشد.</strong>
                <?php endif; ?>
                <p>شماره فاکتور <bdi><?= $escape($number) ?></bdi></p>
                <p>مبلغ <?= $escape(coreToman((int)$invoice['amount_irr'])) ?></p>
                <p>زمان ثبت <bdi><?= $escape(coreDisplayDate($invoice['created_at'])) ?></bdi></p>
            </div>
        <?php endif; ?>
        <?php if (!$user): ?>
            <p>برای مشاهده موجودی و شارژ کیف پول وارد حساب ونوکس شوید.</p>
            <a class="wallet-primary" href="<?= $escape($walletLoginUrl) ?>">ورود و ادامهٔ شارژ</a>
        <?php elseif ($invoice): ?>
            <a href="/user_wallet.php#history">بازگشت به تاریخچهٔ کیف پول</a>
        <?php elseif ($canPay): ?>
            <form method="post" action="/user_wallet.php">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="request_key" value="<?= $escape($requestKey) ?>">
                <label for="wallet-amount"><strong>مبلغ شارژ</strong></label>
                <div class="wallet-options" id="wallet-options" hidden>
                    <?php foreach ([50000, 100000, 250000] as $preset): ?>
                        <button type="button" value="<?= $preset ?>" aria-pressed="<?= $amount === $preset ? 'true' : 'false' ?>"><?= number_format($preset) ?> تومان</button>
                    <?php endforeach; ?>
                </div>
                <div class="wallet-input">
                    <input id="wallet-amount" name="amount_toman" inputmode="numeric" dir="ltr" value="<?= $amount ?>" required aria-describedby="wallet-hint">
                    <span>تومان</span>
                </div>
                <p id="wallet-hint" class="wallet-hint">حداقل شارژ ۱٬۰۰۰ تومان است.</p>
                <button class="wallet-primary" type="submit">ادامه و پرداخت با زرین‌پال</button>
            </form>
        <?php elseif ($error === ''): ?>
            <p class="wallet-hint">شارژ آنلاین موقتاً در دسترس نیست.</p>
        <?php endif; ?>
    </section>
    <?php if ($user && !$invoice && $method === 'GET'): ?>
        <section id="history" class="wallet-panel wallet-history" aria-label="تاریخچه کیف پول">
            <h2>تاریخچه کیف پول</h2>
            <form method="get" action="/user_wallet.php#history" class="wallet-filters">
                <label>از تاریخ <input type="date" name="from" value="<?= $escape($historyFrom) ?>"></label>
                <label>تا تاریخ <input type="date" name="through" value="<?= $escape($historyThrough) ?>"></label>
                <label>نوع تراکنش <select name="type">
                    <option value="">همه</option>
                    <?php foreach (['deposit'=>'واریز سرویس', 'withdraw'=>'برداشت سرویس', 'service_refund'=>'بازگشت وجه', 'gateway_deposit' => 'شارژ درگاه', 'service_purchase' => 'خرید سرویس', 'market_purchase' => 'خرید مارکت', 'admin_adjustment' => 'اصلاح دستی'] as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $historyType === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>وضعیت درخواست شارژ <select name="status">
                    <option value="">همه</option>
                    <?php foreach ($invoiceStatuses as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $historyStatus === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <button type="submit" class="wallet-primary">اعمال فیلترها</button>
                <a href="/user_wallet.php#history">پاک کردن فیلترها</a>
            </form>
            <?php if ($historyError): ?>
                <p role="status">تاریخچه موقتاً در دسترس نیست. دوباره تلاش کنید.</p>
            <?php else: ?>
                <h3>آخرین تراکنش‌ها</h3>
                <?php if (!$transactions): ?><p>تراکنشی ثبت نشده است.</p><?php else: ?>
                    <ul>
                        <?php foreach ($transactions as $transaction): ?>
                            <li>
                                <strong><?= $escape(coreToman((int)($transaction['paid_amount'] ?? $transaction['amount']))) ?></strong>
                                <small><bdi><?= $escape($transaction['service_source']) ?></bdi>
                                    · تغییر موجودی <?= $escape(coreToman((int)$transaction['amount'])) ?>
                                    <?php if ($transaction['reference_id']): ?> · <bdi><?= $escape($transaction['reference_id']) ?></bdi><?php endif; ?>
                                </small>
                                <span><?= $escape($transaction['type'] === 'admin_adjustment'
                                    ? ($transaction['amount'] < 0 ? 'کاهش دستی موجودی' : 'افزایش دستی موجودی')
                                    : ($transactionTypes[$transaction['type']] ?? 'تراکنش کیف پول')) ?></span>
                                <small>موجودی پس از تراکنش: <?= $escape(coreToman((int)$transaction['balance_after'])) ?> · <bdi><?= $escape(coreDisplayDate($transaction['created_at'])) ?></bdi></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <nav aria-label="صفحه‌های تراکنش">
                    <?php if ($transactionPage > 1): ?><a href="<?= $escape($historyPageUrl($transactionPage - 1, $invoicePage)) ?>">تراکنش‌های جدیدتر</a><?php endif; ?>
                    <?php if ($moreTransactions): ?><a href="<?= $escape($historyPageUrl($transactionPage + 1, $invoicePage)) ?>">تراکنش‌های قدیمی‌تر</a><?php endif; ?>
                </nav>
                <h3>درخواست‌های شارژ</h3>
                <?php if (!$walletInvoices): ?><p>درخواست شارژی ثبت نشده است.</p><?php else: ?>
                    <ul>
                        <?php foreach ($walletInvoices as $item): ?>
                            <li>
                                <a href="/user_wallet.php?invoice=<?= rawurlencode($item['invoice_num']) ?>">مشاهده وضعیت و رسید</a>
                                <span><?= $escape(coreToman((int)$item['amount_irr'])) ?></span>
                                <span><?= $escape($invoiceStatuses[invoiceStatus($item)] ?? 'نامشخص') ?></span>
                                <small><bdi><?= $escape($item['invoice_num']) ?></bdi> · <bdi><?= $escape(coreDisplayDate($item['created_at'])) ?></bdi></small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <nav aria-label="صفحه‌های درخواست شارژ">
                    <?php if ($invoicePage > 1): ?><a href="<?= $escape($historyPageUrl($transactionPage, $invoicePage - 1)) ?>">درخواست‌های جدیدتر</a><?php endif; ?>
                    <?php if ($moreInvoices): ?><a href="<?= $escape($historyPageUrl($transactionPage, $invoicePage + 1)) ?>">درخواست‌های قدیمی‌تر</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<script>
    document.querySelectorAll('.js-wallet-copy').forEach(button => {
        if (!navigator.clipboard) return;
        button.hidden = false;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(button.dataset.copy);
                button.textContent = 'کپی شد';
            } catch {
                button.textContent = 'کپی انجام نشد';
            }
        });
    });
    const options = document.getElementById('wallet-options');
    if (options) {
        const amount = document.getElementById('wallet-amount');
        const buttons = options.querySelectorAll('button');
        const updateSelection = () => buttons.forEach(button => {
            button.setAttribute('aria-pressed', String(button.value === amount.value));
        });
        buttons.forEach(button => button.addEventListener('click', () => {
            amount.value = button.value;
            updateSelection();
        }));
        amount.addEventListener('input', updateSelection);
        options.hidden = false;
    }
</script>
</body>
</html>
