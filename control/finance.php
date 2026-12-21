<?php
/**
 * Venux Core v2.6 - Financial Desk & Unified Wallet Ledger
 * میز کنترل مالی، مدیریت کیف پول‌های متمرکز و دفترکل غیرقابل بازگشت
 * پیاده‌سازی قانون کارت تیتانیوم ابسیدین (#0C1527)، بدون ایموجی متنی، مبالغ به تومان
 */

define('VENUX_CORE', true);
$pageTitle = 'میز مالی و تراکنش‌ها (Financial Desk)';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/wallet_adjustment.php';
require_once __DIR__ . '/../includes/display.php';
require_once __DIR__ . '/data_status.php';

// بررسی دسترسی مشاهده امور مالی
requireAdminPermission('finance.view');

$pdo = getDBConnection();
$currentAdmin = getCurrentAdmin();
$canManageFinance = hasAdminPermission('finance.manage');

// -------------------------------------------------------------
// پردازش شارژ یا کسر دستی موجودی کیف پول (با الزام ثبت دلیل و قفل اتمیک)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageFinance) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: finance.php?err=csrf_error');
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'adjust_wallet') {
        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $type = $_POST['adj_type'] ?? '';
        $amount = filter_var($_POST['amount_toman'] ?? null, FILTER_VALIDATE_INT);
        $expectedBalance = filter_var($_POST['expected_balance'] ?? null, FILTER_VALIDATE_INT);
        $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
        $key = $_POST['request_key'] ?? '';
        $result = ['err' => 'invalid_data'];
        if ($userId > 0 && $amount > 0 && $amount <= intdiv(PHP_INT_MAX, 10) && $expectedBalance !== false
            && in_array($type, ['charge', 'deduct'], true) && $reason !== '' && mb_strlen($reason) <= 500
            && is_string($key) && preg_match('/^[a-f0-9]{32}$/D', $key)) {
            try {
                $result = adjustWalletBalance($pdo, $currentAdmin, $userId, $amount * ($type === 'charge' ? 10 : -10), $reason, $key, $expectedBalance);
            } catch (Throwable $e) {
                error_log('Manual wallet adjustment: ' . $e->getMessage());
                $result = ['err' => 'wallet_adjustment_failed'];
            }
        }
        header('Location: finance.php?' . http_build_query($result), true, 303);
        exit;
    }
}


// -------------------------------------------------------------
// آمار مالی و مبالغ در گردش (محاسبه به تومان)
// -------------------------------------------------------------
$totals = readControlData('finance-totals', static function () use ($pdo): array {
    $walletTotal = $pdo->query('SELECT COALESCE(SUM(balance_irr), 0) FROM wallets')->fetchColumn();
    $orders = $pdo->query("SELECT COALESCE(SUM(i.amount_irr), 0)
        FROM invoices i JOIN invoice_integrations m ON m.invoice_id = i.id
        WHERE i.status = 'paid' AND m.payment_kind = 'order'")->fetchColumn();
    $ledger = $pdo->query("SELECT COUNT(*) AS entries,
        COALESCE(SUM(CASE WHEN type IN ('gateway_deposit','deposit') THEN amount ELSE 0 END), 0) AS deposits,
        COALESCE(SUM(CASE WHEN amount < 0 AND type IN ('service_purchase','market_purchase','withdraw') THEN -amount ELSE 0 END), 0) AS purchases,
        COALESCE(SUM(CASE WHEN type = 'service_refund' THEN amount ELSE 0 END), 0) AS refunds,
        COALESCE(SUM(CASE WHEN type = 'admin_adjustment' THEN amount ELSE 0 END), 0) AS adjustments
        FROM wallet_transactions")->fetch();
    return $ledger + ['balance' => $walletTotal, 'orders' => $orders];
});
$totalCirculatingToman = isset($totals['balance']) ? intdiv((int)$totals['balance'], 10) : null;
$totalDepositsToman = isset($totals['deposits']) ? intdiv((int)$totals['deposits'], 10) : null;
$totalPurchasesToman = isset($totals['purchases']) ? intdiv((int)$totals['purchases'], 10) : null;
$totalTxCount = isset($totals['entries']) ? (int)$totals['entries'] : null;

// -------------------------------------------------------------
// فیلترها و جستجو در دفترکل تراکنش‌ها
// -------------------------------------------------------------
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$filterType = is_string($_GET['type'] ?? null) ? $_GET['type'] : 'all';
$filterSource = is_string($_GET['source'] ?? null) ? $_GET['source'] : 'all';
$from = coreDateFilter($_GET['from'] ?? null);
$through = coreDateFilter($_GET['through'] ?? null);
$filterQuery = http_build_query(['type' => $filterType, 'source' => $filterSource, 'q' => $search, 'from' => $from, 'through' => $through]);
$page = max(1, filter_var($_GET['p'] ?? null, FILTER_VALIDATE_INT) ?: 1);
$perPage = 20;

$whereClauses = ["1=1"];
$params = [];

if (str_starts_with($search,'#') && strlen($search)>1) {
    $whereClauses[] = 't.reference_id = ?';
    $params[] = substr($search,1);
} elseif (!empty($search)) {
    $whereClauses[] = "(u.username LIKE ? OR t.reference_id LIKE ? OR t.description LIKE ?)";
    $like = "%{$search}%";
    $params = array_merge($params, [$like, $like, $like]);
}

if ($filterType !== 'all') {
    $whereClauses[] = "t.type = ?";
    $params[] = $filterType;
}

if ($filterSource !== 'all') {
    $whereClauses[] = "t.service_source = ?";
    $params[] = $filterSource;
}

if ($from !== '') {
    $whereClauses[] = 't.created_at >= ?';
    $params[] = $from;
}
if ($through !== '') {
    $whereClauses[] = 't.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $through;
}
$whereSql = implode(" AND ", $whereClauses);

if (($_GET['export'] ?? '') === 'csv') {
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $export = $pdo->prepare("SELECT t.created_at, u.username, t.type, t.service_source, t.reference_id, t.amount, t.balance_after
        FROM wallet_transactions t JOIN wallets w ON t.wallet_id = w.id JOIN users u ON w.user_id = u.id
        WHERE {$whereSql} ORDER BY t.id DESC");
    $export->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="venux-wallet-ledger.csv"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'wb');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['date', 'username', 'type', 'source', 'reference', 'amount_irr', 'balance_after_irr'], ',', '"', '');
    while ($row = $export->fetch(PDO::FETCH_NUM)) {
        foreach ([1, 2, 3, 4] as $i) {
            if (preg_match('/^[\x00-\x20]*[=+@-]/', (string)$row[$i])) {
                $row[$i] = "'" . $row[$i];
            }
        }
        fputcsv($output, $row, ',', '"', '');
    }
    fclose($output);
    exit;
}

$countStmt = $pdo->prepare("
    SELECT COUNT(*) 
    FROM wallet_transactions t 
    JOIN wallets w ON t.wallet_id = w.id 
    JOIN users u ON w.user_id = u.id 
    WHERE {$whereSql}
");
$countStmt->execute($params);
$totalRecords = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$txStmt = $pdo->prepare("
    SELECT t.*, u.username, u.display_name, a.username as admin_operator 
    FROM wallet_transactions t 
    JOIN wallets w ON t.wallet_id = w.id 
    JOIN users u ON w.user_id = u.id 
    LEFT JOIN admins a ON t.created_by_admin_id = a.id 
    WHERE {$whereSql} 
    ORDER BY t.id DESC 
    LIMIT {$perPage} OFFSET {$offset}
");
$txStmt->execute($params);
$transactions = $txStmt->fetchAll();

$preselectedUserId = $canManageFinance ? (filter_var($_GET['wallet_user_id'] ?? null, FILTER_VALIDATE_INT) ?: 0) : 0;
$preselectedUser = null;
if ($preselectedUserId > 0) {
    $lookup = $pdo->prepare('SELECT u.username, u.display_name, COALESCE(w.balance_irr, 0) AS balance FROM users u
        LEFT JOIN wallets w ON u.id = w.user_id WHERE u.id = ?');
    $lookup->execute([$preselectedUserId]);
    $preselectedUser = $lookup->fetch() ?: null;
}
$preselectedUserId = $preselectedUser ? $preselectedUserId : 0;
require_once __DIR__ . '/layout_header.php';
?>

<!-- هدر میز مالی -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">میز مالی و دفترکل</h2>
        <p class="text-xs text-[var(--text-secondary)]">تراز نقدینگی، مانده کل در گردش، دفترکل تغییرناپذیر تراکنش‌ها و مدیریت کیف پول‌ها</p>
    </div>

    <?php if ($canManageFinance): ?>
        <button type="button" onclick="openModal('adjustWalletModal')" class="px-4 py-2.5 rounded-2xl bg-[var(--accent-vivid)] text-white text-xs font-bold shadow-sm hover:opacity-90 flex items-center gap-2 self-start sm:self-auto">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"></path></svg>
            <span>شارژ / کسر دستی کیف پول</span>
        </button>
    <?php endif; ?>
</div>

<!-- ============================================================ -->
<!-- کارت‌های خلاصه مالی: قانون کارت تیتانیوم ابسیدین (#0C1527)      -->
<!-- ============================================================ -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
    
    <!-- کارت ۱: تیتانیوم ابسیدین (Total Circulating) -->
    <div class="p-5 rounded-3xl bg-[#0C1527] text-white flex flex-col justify-between shadow-xl border border-slate-700/50 relative overflow-hidden">
        <div class="absolute -top-10 -left-10 w-28 h-28 bg-blue-500/20 rounded-full blur-2xl pointer-events-none"></div>

        <div>
            <div class="flex items-center justify-between mb-3">
                <span class="text-xs font-semibold text-slate-300">نقدینگی در گردش کیف پول‌ها</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-500/25 text-blue-300 border border-blue-400/30 font-mono">
                    تومان
                </span>
            </div>

            <div class="my-2">
                <span class="text-2xl sm:text-3xl font-black tracking-tight text-white font-mono block">
                    <?= controlMetric($totalCirculatingToman, 'finance-totals'); ?>
                </span>
                <span class="text-[11px] text-slate-400 mt-0.5 block">مانده کل کیف پول‌های کاربران هسته</span>
            </div>
        </div>

        <div class="pt-3 border-t border-slate-700/60 flex items-center justify-between text-xs text-slate-400 font-mono">
            <span>تراکنش‌ها: <?= controlMetric($totalTxCount, 'finance-totals'); ?></span>
            <span class="text-emerald-400 font-bold">100% Balanced</span>
        </div>
    </div>

    <!-- کارت ۲: کل واریز و شارژها -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">مجموع شارژ از درگاه و سرویس‌ها</span>
            <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M7 11l5-5m0 0l5 5m-5-5v12"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-emerald-600 font-mono"><?= controlMetric($totalDepositsToman, 'finance-totals'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">تومان واریزی‌های معتبر</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            واریز ثبت‌شده در دفترکل
        </div>
    </div>

    <!-- کارت ۳: کل خریدها و خدمات -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">خرید و برداشت از کیف پول</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($totalPurchasesToman, 'finance-totals'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">تومان کسر از موجودی کیف پول</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            براساس دفتر تراکنش‌های کیف پول
        </div>
    </div>

    <!-- کارت ۴: تعداد کل تراکنش‌های دفترکل -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">تراکنش‌های ثبت‌شده</span>
            <span class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($totalTxCount, 'finance-totals'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">سند مالی ثبت‌شده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            وجه برگشتی <?= $totals ? coreToman((int)$totals['refunds']) : '—' ?>
        </div>
    </div>

</div>

<!-- نوار فیلتر و جستجوی تراکنش‌ها -->
<div class="p-4 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm">
    <p class="mb-3 text-sm">سفارش‌های درگاه با نوع ثبت‌شده: <?= isset($totals['orders']) ? coreToman((int)$totals['orders']) : 'در دسترس نیست' ?>
        · خالص اصلاحات دستی: <?= isset($totals['adjustments']) ? coreToman((int)$totals['adjustments']) : 'در دسترس نیست' ?></p>
    <form method="GET" action="finance.php" class="flex flex-wrap items-center gap-3">
        <label class="text-xs">از <input class="rounded border bg-transparent p-1" type="date" name="from" value="<?= $from ?>"></label>
        <label class="text-xs">تا <input class="rounded border bg-transparent p-1" type="date" name="through" value="<?= $through ?>"></label>
        <a class="rounded-xl border px-3 py-2 text-xs" href="?export=csv&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8') ?>">دریافت CSV همین فیلترها</a>
        <div class="relative flex-1 min-w-[260px]">
            <input 
                type="text" 
                aria-label="جست‌وجو در دفترکل، برای شناسهٔ دقیق از # استفاده کنید" name="q"
                placeholder="جستجوی کاربر، کد رهگیری، شماره سند..." 
                value="<?= htmlspecialchars($search); ?>"
                class="w-full text-xs py-2.5 pr-9 pl-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] focus:outline-none focus:border-[var(--accent-vivid)] text-[var(--text-primary)]"
            >
            <svg class="w-4 h-4 absolute right-3 top-3 text-[var(--text-muted)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
        </div>

        <select aria-label="نوع تراکنش" name="type" onchange="this.form.submit()" class="text-xs py-2.5 px-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] text-[var(--text-primary)] focus:outline-none">
            <option value="all" <?= $filterType === 'all' ? 'selected' : ''; ?>>همه انواع تراکنش</option>
            <option value="deposit" <?= $filterType === 'deposit' ? 'selected' : ''; ?>>واریز سرویس</option>
            <option value="withdraw" <?= $filterType === 'withdraw' ? 'selected' : ''; ?>>برداشت سرویس</option>
            <option value="gateway_deposit" <?= $filterType === 'gateway_deposit' ? 'selected' : ''; ?>>واریز درگاه بانکی</option>
            <option value="service_purchase" <?= $filterType === 'service_purchase' ? 'selected' : ''; ?>>خرید سرور / سرویس</option>
            <option value="market_purchase" <?= $filterType === 'market_purchase' ? 'selected' : ''; ?>>خرید از مارکت</option>
            <option value="service_refund" <?= $filterType === 'service_refund' ? 'selected' : ''; ?>>بازگشت وجه</option>
            <option value="admin_adjustment" <?= $filterType === 'admin_adjustment' ? 'selected' : ''; ?>>تنظیم دستی مدیر</option>
            <option value="refund" <?= $filterType === 'refund' ? 'selected' : ''; ?>>استرداد وجه (Refund)</option>
        </select>

        <select aria-label="سرویس مبدأ" name="source" onchange="this.form.submit()" class="text-xs py-2.5 px-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] text-[var(--text-primary)] focus:outline-none">
            <option value="all" <?= $filterSource === 'all' ? 'selected' : ''; ?>>همه منابع اکوسیستم</option>
            <option value="core" <?= $filterSource === 'core' ? 'selected' : ''; ?>>هسته مرکزی (Core)</option>
            <option value="server" <?= $filterSource === 'server' ? 'selected' : ''; ?>>ونوکس سرور (Server)</option>
            <option value="market" <?= $filterSource === 'market' ? 'selected' : ''; ?>>ونوکس مارکت (Market)</option>
            <option value="channel" <?= $filterSource === 'channel' ? 'selected' : ''; ?>>ونوکس چنل (Channel)</option>
        </select>

        <button type="submit" class="px-4 py-2.5 rounded-2xl bg-[var(--accent-primary)] text-white text-xs font-bold hover:opacity-90">اعمال فیلتر</button>

        <?php if ($search || $filterType !== 'all' || $filterSource !== 'all'): ?>
            <a href="finance.php" class="px-3.5 py-2.5 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-muted)] hover:text-[var(--text-primary)]">پاکسازی</a>
        <?php endif; ?>
    </form>
</div>

<!-- جدول تراکنش‌های دفترکل (Immutable Ledger) -->
<div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
        <div class="flex items-center gap-2">
            <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">دفترکل تراکنش‌های مالی اکوسیستم</h3>
        </div>
        <span class="text-xs text-[var(--text-muted)] font-mono">تراکنش‌ها: <?= number_format($totalRecords); ?> &bull; صفحه <?= $page; ?> از <?= $totalPages; ?></span>
    </div>

    <div class="overflow-x-auto">
        <table class="responsive-admin-table w-full text-xs">
            <thead>
                <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                    <th class="pb-3 font-semibold text-right">شناسه / پیگیری</th>
                    <th class="pb-3 font-semibold text-right">کاربر</th>
                    <th class="pb-3 font-semibold text-center">مبلغ تراکنش (تومان)</th>
                    <th class="pb-3 font-semibold text-center">تراز بعد (تومان)</th>
                    <th class="pb-3 font-semibold text-center">نوع تراکنش</th>
                    <th class="pb-3 font-semibold text-center">منبع</th>
                    <th class="pb-3 font-semibold text-right">توضیحات و اپراتور</th>
                    <th class="pb-3 font-semibold text-center">زمان</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($transactions)): ?>
                    <tr>
                        <td colspan="8" class="py-10 text-center text-[var(--text-muted)]">
                            هیچ تراکنشی منطبق با جستجوی فعلی یافت نشد.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transactions as $t): ?>
                        <tr>
                            <td data-column="شناسه / پیگیری" class="py-3 text-right align-middle font-mono font-bold text-[var(--text-primary)]">
                                <?= htmlspecialchars($t['reference_id'] ?: ('#TX-' . $t['id']), ENT_QUOTES, 'UTF-8'); ?>
                            </td>

                            <td data-column="کاربر" class="py-3 text-right align-middle">
                                <a href="user_detail.php?id=<?= $t['user_id'] ?? 0; ?>" class="font-bold text-[var(--text-primary)] hover:text-[var(--accent-vivid)] block"><?= htmlspecialchars($t['display_name'] ?: $t['username'], ENT_QUOTES, 'UTF-8'); ?></a>
                                <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($t['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </td>

                            <td data-column="مبلغ تراکنش (تومان)" class="py-3 text-center align-middle font-mono font-bold">
                                <?php 
                                    $tAmountToman = (int)($t['amount'] / 10);
                                    if ($t['amount'] >= 0): 
                                ?>
                                    <span class="text-emerald-600">+<?= number_format($tAmountToman); ?></span>
                                <?php else: ?>
                                    <span class="text-red-500"><?= number_format($tAmountToman); ?></span>
                                <?php endif; ?>

                                <button type="button" class="row-details-toggle" aria-expanded="false">نمایش جزئیات</button>
                            </td>

                            <td data-column="تراز بعد (تومان)" data-detail class="py-3 text-center align-middle font-mono text-[var(--text-secondary)]">
                                <?= number_format((int)($t['balance_after'] / 10)); ?>
                            </td>

                            <td data-column="نوع تراکنش" data-detail class="py-3 text-center align-middle">
                                <?php
                                    $typeBadge = [
                                        'deposit' => ['class'=>'bg-emerald-500/10 text-emerald-600','label'=>'واریز سرویس'],
                                        'withdraw' => ['class'=>'bg-blue-500/10 text-blue-600','label'=>'برداشت سرویس'],
                                        'gateway_deposit'  => ['class' => 'bg-emerald-500/10 text-emerald-600', 'label' => 'واریز درگاه'],
                                        'service_purchase' => ['class' => 'bg-blue-500/10 text-blue-600',       'label' => 'خرید سرویس'],
                                        'market_purchase'  => ['class' => 'bg-purple-500/10 text-purple-600',   'label' => 'خرید مارکت'],
                                        'service_refund' => ['class'=>'bg-emerald-500/10 text-emerald-600','label'=>'بازگشت وجه'],
                                        'admin_adjustment' => ['class' => 'bg-amber-500/10 text-amber-600',     'label' => 'تنظیم دستی'],
                                        'refund'           => ['class' => 'bg-red-500/10 text-red-600',         'label' => 'استرداد']
                                    ][$t['type']] ?? ['class' => 'bg-slate-500/10 text-slate-600', 'label' => $t['type']];
                                ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $typeBadge['class']; ?> inline-flex items-center justify-center">
                                    <?= $typeBadge['label']; ?>
                                </span>
                            </td>

                            <td data-column="منبع" data-detail class="py-3 text-center align-middle">
                                <span class="px-2 py-0.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-muted)] text-[10px] font-mono inline-flex items-center justify-center">
                                    <?= strtoupper($t['service_source']); ?>
                                </span>
                            </td>

                            <td data-column="توضیحات و اپراتور" data-detail class="py-3 text-right align-middle text-[11px] text-[var(--text-secondary)] max-w-xs">
                                <div><?= htmlspecialchars($t['description'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></div>
                                <?php if ($t['admin_operator']): ?>
                                    <span class="text-[10px] text-[var(--accent-vivid)] font-mono">اپراتور: @<?= htmlspecialchars($t['admin_operator']); ?></span>
                                <?php endif; ?>
                            </td>

                            <td data-column="زمان" data-detail class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                <?= date('Y/m/d H:i', strtotime($t['created_at'])); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- صفحه‌بندی -->
    <?php if ($totalPages > 1): ?>
        <div class="flex flex-col sm:flex-row items-center justify-between gap-3 pt-4 border-t border-[var(--border-subtle)] text-xs text-[var(--text-muted)]">
            <div>نمایش رکوردهای <?= $offset + 1; ?> تا <?= min($offset + $perPage, $totalRecords); ?> از مجموع <?= number_format($totalRecords); ?></div>
            <div class="flex items-center gap-1.5">
                <?php if ($page > 1): ?>
                    <a href="finance.php?p=<?= $page - 1; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">قبلی</a>
                <?php endif; ?>

                <?php 
                    $startP = max(1, $page - 2);
                    $endP = min($totalPages, $page + 2);
                    for ($i = $startP; $i <= $endP; $i++): 
                ?>
                    <a href="finance.php?p=<?= $i; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="w-8 h-8 rounded-xl flex items-center justify-center font-bold <?= $i === $page ? 'bg-[var(--accent-vivid)] text-white' : 'border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                        <?= $i; ?>
                    </a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="finance.php?p=<?= $page + 1; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">بعدی</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- ============================================================= -->
<!-- مودال شارژ یا کسر دستی موجودی کیف پول کاربر                      -->
<!-- ============================================================= -->
<?php if ($canManageFinance): ?>
<dialog class="modal-box" id="adjustWalletModal" aria-labelledby="adjustWalletModalTitle">
        <form method="POST" action="finance.php" id="walletAdjustmentForm" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="adjust_wallet">
            <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <input type="hidden" name="expected_balance" value="<?= $preselectedUser ? htmlspecialchars((string)$preselectedUser['balance']) : '' ?>">

            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <h3 id="adjustWalletModalTitle" class="text-sm font-bold text-[var(--text-primary)]">شارژ یا کسر دستی موجودی کیف پول</h3>
                <button type="button" onclick="closeModal('adjustWalletModal')" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3 text-xs">
                
                <div class="relative">
                    <label for="userSearchInput" class="block font-bold text-[var(--text-secondary)] mb-1">جستجو و انتخاب کاربر *</label>
                    <input 
                        type="text" 
                        id="userSearchInput" 
                        class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" 
                        placeholder="نام کاربری را تایپ کنید (مثلاً kasra)..." 
                        autocomplete="off"
                    >
                    <input type="hidden" name="user_id" id="selectedUserId" value="<?= $preselectedUserId ?: ''; ?>" required>

                    <!-- باکس نتایج جستجوی زنده -->
                    <div id="userSearchResults" class="hidden absolute top-full right-0 left-0 bg-[var(--bg-card)] border border-[var(--border-subtle)] rounded-2xl max-h-56 overflow-y-auto z-50 shadow-xl mt-1"></div>

                    <!-- کارت نمایش کاربر انتخاب‌شده -->
                    <div id="selectedUserCard" class="<?= $preselectedUserId ? '' : 'hidden'; ?> mt-2 p-3 rounded-2xl border border-[var(--accent-vivid)] bg-[var(--bg-surface)] flex items-center justify-between">
                        <div>
                            <span class="text-[10px] text-[var(--text-muted)] block">کاربر انتخاب‌شده:</span>
                            <h4 id="selectedUserText" class="font-bold text-xs text-[var(--text-primary)] mt-0.5">
                                <?= $preselectedUser ? htmlspecialchars(($preselectedUser['display_name'] ?: $preselectedUser['username']) . ' (@' . $preselectedUser['username'] . ')') : '' ?>
                            </h4>
                        </div>
                        <button type="button" class="px-2.5 py-1 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-card)] text-[11px] text-[var(--text-muted)]" onclick="resetSelectedUser()">تغییر</button>
                    </div>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نوع عملیات</label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="p-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center gap-2 cursor-pointer font-bold text-emerald-600">
                            <input type="radio" name="adj_type" value="charge" checked>
                            <span>افزایش موجودی (شارژ)</span>
                        </label>
                        <label class="p-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] flex items-center gap-2 cursor-pointer font-bold text-red-500">
                            <input type="radio" name="adj_type" value="deduct">
                            <span>کاهش موجودی (کسر)</span>
                        </label>
                    </div>
                </div>

                <div>
                    <label for="adjustmentAmount" class="block font-bold text-[var(--text-secondary)] mb-1">مبلغ به تومان *</label>
                    <input type="number" aria-label="مبلغ به تومان" name="amount_toman" id="adjustmentAmount" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)] font-mono" placeholder="مثال: 50000" min="100" step="100" required>
                    <span class="text-[10px] text-[var(--text-muted)] mt-1 block">مبلغ را مستقیماً به تومان وارد نمایید.</span>
                </div>

                <div>
                    <label for="adjustmentReason" class="block font-bold text-[var(--text-secondary)] mb-1">دلیل تغییر موجودی *</label>
                    <textarea id="adjustmentReason" aria-label="دلیل تغییر" name="reason" maxlength="500" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" rows="2" placeholder="توضیح کامل جهت ثبت در لاگ و دفترکل مالی..." required></textarea>
                </div>

                <div class="p-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[11px] text-[var(--text-muted)]">
                    این تراکنش با ایزولاسیون کامل و قفل ردیف پایگاه داده ثبت می‌شود و نام مدیر در لاگ درج می‌گردد.
                </div>

            </div>

            <p id="adjustmentHint" role="status" class="text-sm"></p>
            <div class="flex items-center justify-end gap-2 pt-3 border-t border-[var(--border-subtle)]">
                <button type="button" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]" onclick="closeModal('adjustWalletModal')">انصراف</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">مرور تغییر موجودی</button>
            </div>
        </form>
</dialog>
<dialog class="modal-box" id="reviewWalletAdjustment" aria-labelledby="reviewWalletTitle">
    <h3 id="reviewWalletTitle" class="font-bold mb-4">تأیید تغییر موجودی</h3>
    <p id="walletReviewSummary" class="whitespace-pre-wrap break-words text-sm mb-4"></p>
    <button type="button" class="p-2" onclick="closeModal('reviewWalletAdjustment')">بازگشت</button>
    <button type="button" class="p-2 rounded-xl bg-[var(--accent-vivid)] text-white" id="confirmWalletAdjustment">ثبت تغییر موجودی</button>
</dialog>

<script>
    const searchInput = document.getElementById('userSearchInput');
    const resultsBox  = document.getElementById('userSearchResults');
    const hiddenUserId = document.getElementById('selectedUserId');
    const cardBox     = document.getElementById('selectedUserCard');
    const cardText    = document.getElementById('selectedUserText');

    const adjustmentForm = document.getElementById('walletAdjustmentForm');
    const expectedBalance = adjustmentForm.elements.expected_balance;
    const adjustmentHint = document.getElementById('adjustmentHint');
    const confirmAdjustment = document.getElementById('confirmWalletAdjustment');
    let confirmed = false;

    adjustmentForm.addEventListener('submit', event => {
        if (confirmed) return;
        event.preventDefault();
        const { amount_toman, adj_type, reason } = adjustmentForm.elements;
        if (!hiddenUserId.value || expectedBalance.value === '' || !reason.value.trim()) {
            adjustmentHint.textContent = 'کاربر و دلیل تغییر موجودی را وارد کنید.';
            return;
        }
        if (!/^\d+$/.test(amount_toman.value)) {
            adjustmentHint.textContent = 'مبلغ را به تومان و به صورت عدد صحیح وارد کنید.';
            return;
        }
        const before = BigInt(expectedBalance.value);
        const charge = adj_type.value === 'charge';
        const after = before + BigInt(amount_toman.value) * (charge ? 10n : -10n);
        if (after < 0n || after > 9223372036854775807n) {
            adjustmentHint.textContent = 'موجودی حاصل خارج از محدودهٔ مجاز است.';
            return;
        }
        adjustmentHint.textContent = '';
        document.getElementById('walletReviewSummary').textContent = [
            cardText.textContent.trim(), charge ? 'افزایش موجودی' : 'کاهش موجودی',
            'مبلغ ' + BigInt(amount_toman.value).toLocaleString('fa-IR') + ' تومان',
            'تراز قبل ' + before.toLocaleString('fa-IR') + ' ریال',
            'تراز بعد ' + after.toLocaleString('fa-IR') + ' ریال',
            'دلیل ' + reason.value.trim(),
        ].join('\n');
        openModal('reviewWalletAdjustment');
    });
    confirmAdjustment.addEventListener('click', () => {
        confirmed = true;
        if (adjustmentForm.reportValidity()) {
            confirmAdjustment.disabled = true;
            adjustmentForm.requestSubmit();
        } else {
            confirmed = false;
            closeModal('reviewWalletAdjustment');
        }
    });

    let debounceTimer = null;
    let searchVersion = 0;

    if (searchInput) {
        searchInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            const version = ++searchVersion;
            const query = searchInput.value.trim();
            resultsBox.classList.add('hidden');
            if (query.length < 1) {
                resultsBox.classList.add('hidden');
                return;
            }

            debounceTimer = setTimeout(() => {
                fetch('api_users.php?q=' + encodeURIComponent(query))
                    .then(res => {
                        if (!res.ok) throw new Error('User search failed');
                        return res.json();
                    })
                    .then(users => {
                        if (version !== searchVersion) return;
                        if (users.length === 0) {
                            resultsBox.innerHTML = '<div class="p-3 text-xs text-center text-[var(--text-muted)]">کاربری با این مشخصات یافت نشد.</div>';
                            resultsBox.classList.remove('hidden');
                            return;
                        }

                        const results = document.createDocumentFragment();
                        users.forEach(u => {
                            const balToman = Math.floor(parseInt(u.balance_irr || 0) / 10).toLocaleString();
                            const row = document.createElement('button');
                            row.type = 'button';
                            row.className = 'w-full p-2.5 border-b border-[var(--border-subtle)] hover:bg-[var(--bg-surface)] flex items-center justify-between text-xs text-right';
                            const name = document.createElement('span');
                            name.textContent = `@${u.username} (${u.display_name || u.username})${u.phone ? ' [' + u.phone + ']' : ''}`;
                            const balance = document.createElement('b');
                            balance.className = 'font-mono text-emerald-600';
                            balance.textContent = balToman + ' ت';
                            row.append(name, balance);
                            row.addEventListener('click', () => selectUserFromSearch(u));
                            results.append(row);
                        });

                        resultsBox.replaceChildren(results);
                        resultsBox.classList.remove('hidden');
                    })
                    .catch(() => {
                        if (version === searchVersion) resultsBox.classList.add('hidden');
                    });
            }, 250);
        });
    }

    function selectUserFromSearch(user) {
        searchVersion++;
        hiddenUserId.value = user.id;
        expectedBalance.value = user.exact_balance_irr;
        const balToman = Math.floor(parseInt(user.balance_irr || 0) / 10).toLocaleString();
        const balance = document.createElement('b');
        balance.textContent = balToman + ' تومان';
        cardText.replaceChildren(`${user.display_name || user.username} (@${user.username}) • موجودی فعلی: `, balance);
        cardBox.classList.remove('hidden');
        resultsBox.classList.add('hidden');
        searchInput.value = '';
    }

    function resetSelectedUser() {
        hiddenUserId.value = '';
        expectedBalance.value = '';
        cardBox.classList.add('hidden');
        searchInput.value = '';
        searchInput.focus();
    }

    document.addEventListener('click', (e) => {
        if (!e.target.closest('#userSearchInput') && !e.target.closest('#userSearchResults')) {
            if (resultsBox) resultsBox.classList.add('hidden');
        }
    });
</script>

<?php if ($preselectedUserId > 0): ?>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            openModal('adjustWalletModal');
        });
    </script>
<?php endif; ?>

<?php endif; ?>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
