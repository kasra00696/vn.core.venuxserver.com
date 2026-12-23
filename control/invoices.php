<?php
/**
 * Venux Core v2.6 - Invoices Management & Real-time Tracking
 * مدیریت و پایش فاکتورهای ۱۰ دقیقه‌ای صادرشده توسط هسته مرکزی و درگاه زرین‌پال
 * بدون ایموجی متنی، پالت دوگانه ونوکس، مبالغ به تومان
 */

define('VENUX_CORE', true);
$pageTitle = 'مدیریت فاکتورهای پرداخت ۱۰ دقیقه‌ای';
$currentPage = 'invoices.php';

require_once __DIR__ . '/../includes/auth.php';
requireAdminPermission('finance.view');
require_once __DIR__.'/../includes/invoice_payment.php';
require_once __DIR__ . '/layout_header.php';
require_once __DIR__ . '/data_status.php';
require_once __DIR__ . '/../includes/display.php';
require_once __DIR__ . '/../core/ModuleManager.php';

$canStartPayment = VenuxModuleManager::isModuleEnabled('payment_zarinpal');
if (!$canStartPayment) {
    echo '<p role="status" class="rounded-xl border border-amber-500 p-3">صدور و شروع پرداخت تازه غیرفعال است. فاکتورهای موجود همچنان قابل پیگیری هستند.</p>';
}

if (!isset($pdo) || !$pdo) {
    $pdo = getDBConnection();
}

// فیلترها و صفحه‌بندی
$statusFilter = is_string($_GET['status'] ?? null) ? trim($_GET['status']) : '';
$typeFilter   = is_string($_GET['type'] ?? null) ? $_GET['type'] : '';
$typeLabels   = ['order' => 'خرید محصول', 'wallet_topup' => 'شارژ کیف پول'];
$typeFilter   = isset($typeLabels[$typeFilter]) ? $typeFilter : '';
$search       = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$page         = max(1, filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT) ?: 1);
$perPage      = 20;

$whereClauses = [];
$params = [];

$statusFilter = in_array($statusFilter, ['pending', 'expired', 'paid', 'failed', 'canceled', 'review'], true) ? $statusFilter : '';
$filterQuery = array_filter(['status' => $statusFilter, 'type' => $typeFilter, 'q' => $search], static fn($value) => $value !== '');
$invoiceListUrl = static fn(array $overrides): string => 'invoices.php?' . htmlspecialchars(http_build_query($overrides + $filterQuery));
if ($statusFilter !== '') $whereClauses[] = coreInvoiceFilter($statusFilter);
if ($typeFilter !== '') {
    $whereClauses[] = 'm.payment_kind = ?';
    $params[] = $typeFilter;
}

if (preg_match('/^INV-[a-f0-9]{32}$/Di',$search)) {
    $whereClauses[] = 'i.invoice_num = ?';
    $params[] = $search;
} elseif (!empty($search)) {
    $whereClauses[] = "(i.invoice_num LIKE ? OR i.authority LIKE ? OR i.payment_ref_id LIKE ? OR u.username LIKE ? OR i.client_order_id LIKE ?)";
    $term = "%{$search}%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = !empty($whereClauses) ? "WHERE " . implode(" AND ", $whereClauses) : "";

// شمارش کل فاکتورها
$totalRecords = readControlData('invoice-count', static function () use ($pdo, $whereSql, $params) {
    $countStmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM invoices i 
        LEFT JOIN invoice_integrations m ON m.invoice_id = i.id
        LEFT JOIN users u ON i.user_id = u.id 
        {$whereSql}
    ");
    $countStmt->execute($params);
    return (int)$countStmt->fetchColumn();
});

$totalPages = max(1, (int)ceil(($totalRecords ?? 0) / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

// دریافت لیست فاکتورها
$invoices = $totalRecords === null ? null : readControlData('invoice-list', static function () use ($pdo, $whereSql, $params, $perPage, $offset) {
    $querySql = "
        SELECT i.*, m.payment_kind, u.username, u.display_name, u.email, u.phone,
               TIMESTAMPDIFF(SECOND, NOW(), i.expires_at) AS checkout_seconds
        FROM invoices i 
        LEFT JOIN invoice_integrations m ON m.invoice_id = i.id
        LEFT JOIN users u ON i.user_id = u.id 
        {$whereSql}
        ORDER BY i.id DESC 
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $stmt = $pdo->prepare($querySql);
    $stmt->execute($params);
    return $stmt->fetchAll();
});
$listSource = $totalRecords === null ? 'invoice-count' : 'invoice-list';

// آمار کلی
$stats = readControlData('invoice-stats', static function () use ($pdo) {
    $stats['total']   = (int)$pdo->query("SELECT COUNT(*) FROM invoices")->fetchColumn();
    $stats['paid']    = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'paid'")->fetchColumn();
    $stats['pending'] = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'pending' AND expires_at > NOW() AND authority IS NOT NULL")->fetchColumn();
    $stats['expired'] = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE status = 'expired' OR (status = 'pending' AND expires_at <= NOW() AND authority IS NOT NULL)")->fetchColumn();
    return $stats;
});
?>

<!-- هدر فاکتورها -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">مدیریت فاکتورها</h2>
        <p class="text-xs text-[var(--text-secondary)]">پایش فاکتورهای ۱۰ دقیقه‌ای، وضعیت تسویه درگاه شاپرک زرین‌پال و کال‌بک‌ها</p>
    </div>

    <div class="flex items-center gap-2">
        <a href="settings.php" class="px-3.5 py-2 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-bold text-[var(--text-secondary)] hover:text-[var(--text-primary)] flex items-center gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path><circle cx="12" cy="12" r="3"></circle></svg>
            <span>تنظیمات درگاه زرین‌پال</span>
        </a>
    </div>
</div>

<!-- کارت‌های شاخص فاکتورها -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
    
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">کل فاکتورها</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($stats['total'] ?? null, 'invoice-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">فاکتور ثبت‌شده در سیستم</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            تولیدشده توسط سرویس‌های ونوکس
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">پرداخت‌های موفق</span>
            <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-emerald-600 font-mono"><?= controlMetric($stats['paid'] ?? null, 'invoice-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">تسویه‌شده با شاپرک</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            اعتبارسنجی قطعی از زرین‌پال
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">در انتظار پرداخت</span>
            <span class="w-8 h-8 rounded-xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-amber-600 font-mono"><?= controlMetric($stats['pending'] ?? null, 'invoice-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">در بازه ۱۰ دقیقه‌ای فعال</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            مهلت تا زمان انقضا
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">منقضی‌شده</span>
            <span class="w-8 h-8 rounded-xl bg-red-500/10 text-red-500 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-red-500 font-mono"><?= controlMetric($stats['expired'] ?? null, 'invoice-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">پایان مهلت پرداخت</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            ابطال خودکار جهت امنیت مالی
        </div>
    </div>

</div>

<!-- نوار فیلتر و جستجو -->
<div class="p-4 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm">
    <form method="GET" action="invoices.php" class="flex flex-col md:flex-row items-center justify-between gap-3">
        
        <div class="flex flex-wrap items-center gap-2 text-xs w-full md:w-auto">
            <?php foreach (['' => 'همه', 'paid' => 'پرداخت‌شده', 'pending' => 'در انتظار', 'review' => 'نیازمند بررسی', 'expired' => 'منقضی‌شده'] as $status => $label): ?>
                <a href="<?= $invoiceListUrl(['status' => $status]) ?>"
                   class="px-3 py-1.5 rounded-xl <?= $statusFilter === $status ? 'bg-[var(--accent-vivid)] text-white font-bold' : 'border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)]' ?>"
                   <?= $statusFilter === $status ? 'aria-current="page"' : '' ?>><?= $label ?></a>
            <?php endforeach; ?>
        </div>

        <div class="flex items-center gap-2 w-full md:w-auto flex-1 max-w-md">
            <?php if ($statusFilter): ?><input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>"><?php endif; ?>
            <select name="type" aria-label="نوع پرداخت" class="rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-2 py-2 text-xs">
                <option value="">همه نوع‌ها</option>
                <?php foreach ($typeLabels as $kind => $label): ?>
                    <option value="<?= $kind ?>" <?= $typeFilter === $kind ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
            <div class="relative flex-1">
                <input 
                    type="text" 
                    aria-label="جست‌وجوی فاکتور" name="q"
                    placeholder="جستجو با فاکتور، کد پیگیری، کاربر..." 
                    value="<?= htmlspecialchars($search); ?>"
                    class="w-full text-xs py-2 pr-9 pl-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] focus:outline-none focus:border-[var(--accent-vivid)] text-[var(--text-primary)]"
                >
                <svg class="w-4 h-4 absolute right-3 top-2.5 text-[var(--text-muted)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            </div>
            <button type="submit" class="px-4 py-2 rounded-2xl bg-[var(--accent-primary)] text-white text-xs font-bold hover:opacity-90">جستجو</button>
            <?php if ($search || $statusFilter || $typeFilter): ?>
                <a href="invoices.php" class="px-3 py-2 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-muted)]">پاکسازی</a>
            <?php endif; ?>
        </div>

    </form>
</div>

<!-- جدول فاکتورها -->
<div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
        <div class="flex items-center gap-2">
            <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">فهرست فاکتورهای ۱۰ دقیقه‌ای</h3>
        </div>
        <span class="text-xs text-[var(--text-muted)] font-mono"><?php if ($invoices !== null): ?>تعداد <?= number_format($totalRecords) ?> &bull; صفحه <?= $page ?> از <?= $totalPages ?><?php endif; ?></span>
    </div>

    <div class="overflow-x-auto">
        <table class="responsive-admin-table w-full text-xs">
            <thead>
                <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                    <th class="pb-3 font-semibold text-right">شماره فاکتور</th>
                    <th class="pb-3 font-semibold text-right">کاربر / مشتری</th>
                    <th class="pb-3 font-semibold text-center">مبلغ (تومان)</th>
                    <th class="pb-3 font-semibold text-center">سرویس مبدا</th>
                    <th class="pb-3 font-semibold text-center">وضعیت</th>
                    <th class="pb-3 font-semibold text-center">شناسه زرین‌پال / رهگیری</th>
                    <th class="pb-3 font-semibold text-center">مهلت ۱۰ دقیقه</th>
                    <th class="pb-3 font-semibold text-left">عملیات</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if ($invoices === null): ?>
                    <tr><td colspan="8" class="py-10 text-center" role="status"><?= htmlspecialchars(controlDataUnavailable($listSource)) ?></td></tr>
                <?php elseif (!$invoices): ?>
                    <tr>
                        <td colspan="8" class="py-10 text-center text-[var(--text-muted)]">
                            هیچ فاکتوری با مشخصات جستجوشده یافت نشد.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($invoices as $inv): ?>
                        <?php 
                            $isPending = ($inv['status'] === 'pending' && !empty($inv['authority']));
                            $secsLeft  = (int)$inv['checkout_seconds'];
                            $isExpired = ($inv['status'] === 'expired' || ($isPending && $secsLeft <= 0));
                            $invToman  = (int)($inv['amount_irr'] / 10);
                        ?>
                        <tr>
                            <td data-column="شماره فاکتور" class="py-3 text-right align-middle">
                                <span class="font-bold font-mono text-[var(--text-primary)] block"><?= htmlspecialchars($inv['invoice_num']); ?></span>
                                <span class="text-[10px] text-[var(--text-muted)] line-clamp-1 max-w-xs"><?= htmlspecialchars($inv['description'] ?: '—'); ?></span>
                                <?php if (isset($typeLabels[$inv['payment_kind']])): ?>
                                    <span class="text-xs"><?= $typeLabels[$inv['payment_kind']] ?></span>
                                <?php endif; ?>
                                <?php if ($inv['client_order_id']): ?><bdi class="block text-xs"><?= htmlspecialchars($inv['client_order_id']) ?></bdi><?php endif; ?>
                            </td>

                            <td data-column="کاربر / مشتری" data-detail class="py-3 text-right align-middle">
                                <?php if ($inv['username']): ?>
                                    <a href="user_detail.php?id=<?= $inv['user_id']; ?>" class="font-bold text-[var(--text-primary)] hover:text-[var(--accent-vivid)] block"><?= htmlspecialchars($inv['display_name'] ?: $inv['username']); ?></a>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($inv['username']); ?></span>
                                <?php else: ?>
                                    <span class="text-[var(--text-muted)]">کاربر مهمان</span>
                                <?php endif; ?>
                            </td>

                            <td data-column="مبلغ (تومان)" class="py-3 text-center align-middle font-mono font-bold text-[var(--text-primary)]">
                                <?= number_format($invToman); ?>
                            </td>

                            <td data-column="سرویس مبدا" data-detail class="py-3 text-center align-middle">
                                <span class="px-2 py-0.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[10px] font-mono text-[var(--text-secondary)] inline-flex items-center justify-center">
                                    <?= htmlspecialchars($inv['client_id']); ?>
                                </span>
                            </td>

                            <td data-column="وضعیت" class="py-3 text-center align-middle">
                                <?php if ($inv['status'] === 'paid'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">پرداخت موفق</span>
                                <?php elseif ($isExpired): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-500 inline-flex items-center justify-center">منقضی‌شده</span>
                                <?php elseif ($isPending): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 font-mono inline-flex items-center justify-center">
                                        در انتظار (<?= max(0, ceil($secsLeft / 60)); ?> دقیقه)
                                    </span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-500/10 text-slate-500 inline-flex items-center justify-center"><?= $inv['status'] === 'canceled' ? 'لغوشده' : 'صدور یا پرداخت ناموفق' ?></span>
                                <?php endif; ?>
                            </td>

                            <td data-column="شناسه زرین‌پال / رهگیری" data-detail class="py-3 text-center align-middle font-mono text-[11px]">
                                <?php if ($inv['payment_ref_id']): ?>
                                    <div class="text-emerald-600 font-bold">Ref: <?= htmlspecialchars($inv['payment_ref_id']); ?></div>
                                <?php endif; ?>
                                <?php if ($inv['authority']): ?>
                                    <div class="text-[var(--text-muted)] text-[10px]"><?= htmlspecialchars(substr($inv['authority'], 0, 14)) . '...'; ?></div>
                                <?php endif; ?>
                            </td>

                            <td data-column="مهلت ۱۰ دقیقه" data-detail class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                <?= htmlspecialchars(coreDisplayDate($inv['expires_at'])) ?>
                            </td>

                            <td data-column="عملیات" class="py-3 text-left align-middle">
                                <a href="invoice_detail.php?invoice=<?= urlencode($inv['invoice_num']); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] text-xs font-bold inline-flex">پرونده فاکتور</a>
                                <?php if ($canStartPayment && $isPending && !$isExpired): ?>
                                <a href="../pay.php?invoice=<?= urlencode($inv['invoice_num']); ?>" target="_blank" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] hover:border-[var(--accent-vivid)] text-xs font-bold inline-flex items-center justify-center">
                                    صفحه پرداخت ←
                                </a>
                                <?php endif; ?>

                                <button type="button" class="row-details-toggle" aria-expanded="false">نمایش جزئیات</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- صفحه‌بندی -->
    <?php if ($invoices !== null && $totalPages > 1): ?>
        <div class="flex flex-col sm:flex-row items-center justify-between gap-3 pt-4 border-t border-[var(--border-subtle)] text-xs text-[var(--text-muted)]">
            <div>نمایش صفحه <?= $page; ?> از <?= $totalPages; ?> (کل فاکتورها: <?= number_format($totalRecords); ?>)</div>
            <div class="flex items-center gap-1.5">
                <?php if ($page > 1): ?>
                    <a href="<?= $invoiceListUrl(['page' => $page - 1]) ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">قبلی</a>
                <?php endif; ?>

                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                    <a href="<?= $invoiceListUrl(['page' => $p]) ?>" class="w-8 h-8 rounded-xl flex items-center justify-center font-bold <?= $p === $page ? 'bg-[var(--accent-vivid)] text-white' : 'border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                        <?= $p; ?>
                    </a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?= $invoiceListUrl(['page' => $page + 1]) ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">بعدی</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
