<?php
/**
 * Venux Core v2.6 - User Hub (مدیریت متمرکز کاربران)
 * بهینه‌سازی‌شده برای مقیاس‌پذیری بالا، پالت دوگانه ونوکس، بدون ایموجی متنی
 */

define('VENUX_CORE', true);
$pageTitle = 'مدیریت کاربران (User Hub)';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_auth.php';
requireAdminPermission('users.view');

$pdo = getDBConnection();
$canManageUsers = hasAdminPermission('users.manage');
$canViewFinance = hasAdminPermission('finance.view');

// -------------------------------------------------------------
// پردازش عملیات کاربران (تغییر وضعیت مسدودسازی، وریفای و افزودن کاربر)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageUsers) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: users.php?err=csrf_error');
        exit;
    }
    $action = $_POST['action'] ?? '';

    // مسدودسازی یا فعال‌سازی آنی کاربر
    if ($action === 'toggle_status') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT status FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $currentStatus = $stmt->fetchColumn();

        if ($currentStatus !== false) {
            $newStatus = ($currentStatus === 'active') ? 'banned' : 'active';
            try {
                $pdo->beginTransaction();
                $changed = $pdo->prepare("UPDATE users SET status = ? WHERE id = ? AND status = ?");
                $changed->execute([$newStatus, $userId, $currentStatus]);
                if ($changed->rowCount() === 1 && $newStatus !== 'active') {
                    revokeCoreUserTokens($pdo, $userId);
                    invalidateCorePasswordResets($pdo, $userId);
                }
                $pdo->commit();
                header('Location: users.php?msg=user_status');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('User status: ' . $e->getMessage());
                header('Location: users.php?err=user_status_failed');
            }
            exit;
        }
    }

    // تایید دستی هویت کاربر (Verify)
    if ($action === 'verify_user') {
        $userId     = (int)($_POST['user_id'] ?? 0);
        $nationalId = trim($_POST['national_id'] ?? '');
        $address    = trim($_POST['address'] ?? '');

        $pdo->prepare("
            UPDATE users 
            SET is_verified = 1, 
                national_id = ?, 
                address = ?
            WHERE id = ?
        ")->execute([$nationalId ?: null, $address ?: null, $userId]);

        header('Location: users.php?msg=user_status');
        exit;
    }

    // افزودن کاربر دستی جدید از داخل پنل
    if ($action === 'create_user') {
        $username    = trim($_POST['username'] ?? '');
        $displayName = trim($_POST['display_name'] ?? '');
        $phone       = corePhone($_POST['phone'] ?? '') ?: null;
        $email       = trim($_POST['email'] ?? '') ?: null;
        $password    = $_POST['password'] ?? '';
        $isVerified  = !empty($_POST['is_verified']) ? 1 : 0;
        $nationalId  = trim($_POST['national_id'] ?? '') ?: null;
        $address     = trim($_POST['address'] ?? '') ?: null;

        if (empty($username) || (empty($phone) && empty($email)) || !coreValidPassword($password)
            || ($phone !== null && !preg_match('/^09[0-9]{9}$/D', $phone))
            || ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL))
        ) {
            header('Location: users.php?err=invalid_data');
            exit;
        }

        $uuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x', mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0x0fff) | 0x4000, mt_rand(0, 0x3fff) | 0x8000, mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff));
        $passHash = password_hash($password, PASSWORD_BCRYPT);

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO users (uuid, username, display_name, phone, phone_verified_at, email, email_verified_at, national_id, address, password_hash, is_verified, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
            ");

            $stmt->execute([
                $uuid, $username, $displayName ?: $username, $phone, null, $email, null, $nationalId, $address, $passHash, $isVerified
            ]);

            $newUserId = $pdo->lastInsertId();
            // ایجاد خودکار کیف پول برای کاربر
            $pdo->prepare("INSERT INTO wallets (user_id, balance_irr) VALUES (?, 0)")->execute([$newUserId]);

            $pdo->commit();
            header('Location: users.php?msg=user_created');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Admin user creation: ' . $e->getMessage());
            header('Location: users.php?err=user_creation_failed');
            exit;
        }
    }
}

// -------------------------------------------------------------
// فیلترها، جستجو و صفحه‌بندی بهینه (Pagination)
// -------------------------------------------------------------
$search = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$filterType = $_GET['type'] ?? 'all';
if (!in_array($filterType, ['all', 'verified', 'unverified', 'banned'], true)) {
    $filterType = 'all';
}
$page = max(1, filter_var($_GET['p'] ?? null, FILTER_VALIDATE_INT) ?: 1);
$perPage = filter_var($_GET['limit'] ?? null, FILTER_VALIDATE_INT);
$perPage = in_array($perPage, [15, 30, 60], true) ? $perPage : 15;
$sortOptions = [
    'newest' => ['جدیدترین عضویت', 'u.created_at DESC, u.id DESC'],
    'oldest' => ['قدیمی‌ترین عضویت', 'u.created_at ASC, u.id ASC'],
    'username' => ['نام کاربری', 'u.username ASC, u.id ASC'],
];
if ($canViewFinance) {
    $sortOptions['balance'] = ['بیشترین موجودی', 'COALESCE(w.balance_irr, 0) DESC, u.id DESC'];
}
$sort = is_string($_GET['sort'] ?? null) && isset($sortOptions[$_GET['sort']]) ? $_GET['sort'] : 'newest';
$orderBy = $sortOptions[$sort][1];
$status = $_GET['status'] ?? '';
$statusOptions = ['active' => 'فعال', 'suspended' => 'معلق', 'banned' => 'مسدود'];
$status = is_string($status) && isset($statusOptions[$status]) ? $status : '';
$queryFilters = ['q' => $search, 'type' => $filterType, 'status' => $status, 'sort' => $sort, 'limit' => $perPage];
$usersUrl = static fn(array $overrides = []): string => htmlspecialchars(
    'users.php?' . http_build_query(array_replace($queryFilters, $overrides)), ENT_QUOTES, 'UTF-8'
);

$whereClauses = ["1=1"];
$params = [];

// جستجوی چندمعیاره با ایندکس
if (preg_match('/^#[1-9][0-9]*$/D',$search)) {
    $whereClauses[] = 'u.id = ?';
    $params[] = substr($search,1);
} elseif (preg_match('/^09[0-9]{9}$/D',$search) || filter_var($search,FILTER_VALIDATE_EMAIL)) {
    $whereClauses[] = '(u.phone = ? OR u.email = ?)';
    $params = [$search,$search];
} elseif ($search !== '') {
    $whereClauses[] = "(u.username LIKE ? ESCAPE '!' OR u.phone LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!' OR u.national_id LIKE ? ESCAPE '!' OR u.display_name LIKE ? ESCAPE '!')";
    $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like]);
}
if ($status !== '') {
    $whereClauses[] = 'u.status = ?';
    $params[] = $status;
}

// فیلتر نوع کاربر
if ($filterType === 'verified') {
    $whereClauses[] = "u.is_verified = 1";
} elseif ($filterType === 'unverified') {
    $whereClauses[] = "u.is_verified = 0";
} elseif ($filterType === 'banned') {
    $whereClauses[] = "u.status IN ('banned', 'suspended')";
}

$whereSql = implode(" AND ", $whereClauses);

$usersList = [];
$totalRecords = $offset = 0;
$totalPages = 1;
$loadFailed = false;
$stats = [];
try {
    $stats = $pdo->query("SELECT COUNT(*) AS all_users,
        COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_users,
        COUNT(CASE WHEN is_verified = 1 THEN 1 END) AS verified_users,
        COUNT(CASE WHEN status IN ('suspended', 'banned') THEN 1 END) AS restricted_users
        FROM users")->fetch();
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE {$whereSql}");
    $countStmt->execute($params);
    $totalRecords = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRecords / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // دریافت صفحه جاری همراه با بالانس کیف پول (Query فوق‌سریع)
    $walletSelect = $canViewFinance ? ', w.balance_irr' : '';
    $walletJoin = $canViewFinance ? 'LEFT JOIN wallets w ON u.id = w.user_id' : '';
    $sql = "
        SELECT u.id, u.uuid, u.username, u.display_name, u.phone, u.email, u.national_id,
               u.address, u.is_verified, u.status, u.created_at {$walletSelect}
        FROM users u
        {$walletJoin}
        WHERE {$whereSql}
        ORDER BY {$orderBy}
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $dataStmt = $pdo->prepare($sql);
    $dataStmt->execute($params);
    $usersList = $dataStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Users page: ' . $e->getMessage());
    $loadFailed = true;
    http_response_code(503);
}
require_once __DIR__ . '/layout_header.php';
?>

<!-- هدر و کنترل‌های هاب کاربران -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">مدیریت کاربران</h2>
        <p class="text-xs text-[var(--text-secondary)]">پایگاه جامع هویت کاربران، استعلام اطلاعات، وضعیت وریفای و تراز کیف پول</p>
    </div>

    <?php if ($canManageUsers): ?>
        <button type="button" onclick="openModal('createUserModal')" class="px-4 py-2.5 rounded-2xl bg-[var(--accent-vivid)] text-white text-xs font-bold shadow-sm hover:opacity-90 flex items-center gap-2 self-start sm:self-auto">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"></path></svg>
            <span>افزودن کاربر دستی</span>
        </button>
    <?php endif; ?>
</div>

<?php if ($loadFailed): ?>
    <div role="alert" class="rounded-2xl border border-red-500/30 bg-red-500/10 p-4 text-sm">
        بارگذاری کاربران انجام نشد. ساختار جدول کاربران و کیف پول را در دیتابیس بررسی کنید.
    </div>
<?php else: ?>
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <?php foreach (['all_users' => 'کل کاربران', 'active_users' => 'فعال', 'verified_users' => 'احراز هویت‌شده', 'restricted_users' => 'معلق یا مسدود'] as $key => $label): ?>
            <div class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4">
                <div class="text-xs text-[var(--text-secondary)]"><?= $label; ?></div>
                <div class="mt-1 text-xl font-black text-[var(--text-primary)]"><?= number_format((int)$stats[$key]); ?></div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<form method="GET" action="users.php" class="grid grid-cols-2 gap-3 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 lg:grid-cols-6">
    <label class="col-span-2 text-xs">
        <span class="mb-1 block">جستجوی کاربر</span>
        <input type="search" name="q" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8'); ?>" placeholder="نام، نام کاربری، موبایل، ایمیل یا کد ملی" class="w-full rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-3 py-2">
    </label>
    <?php foreach ([
        'type' => ['احراز هویت', $filterType, ['all' => 'همه', 'verified' => 'تأییدشده', 'unverified' => 'تأییدنشده', 'banned' => 'معلق یا مسدود']],
        'status' => ['وضعیت حساب', $status, ['' => 'همه'] + $statusOptions],
        'sort' => ['ترتیب نمایش', $sort, array_map(static fn(array $option): string => $option[0], $sortOptions)],
        'limit' => ['تعداد در صفحه', $perPage, [15 => '۱۵', 30 => '۳۰', 60 => '۶۰']],
    ] as $field => [$label, $selected, $options]): ?>
        <label class="text-xs">
            <span class="mb-1 block"><?= $label; ?></span>
            <select name="<?= $field; ?>" class="w-full rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-3 py-2">
                <?php foreach ($options as $value => $text): ?>
                    <option value="<?= htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); ?>" <?= $value === $selected ? 'selected' : ''; ?>><?= $text; ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    <?php endforeach; ?>
    <div class="col-span-full flex items-center gap-2">
        <button type="submit" class="rounded-xl bg-[var(--accent-vivid)] px-4 py-2 text-xs font-bold text-white">اعمال فیلترها</button>
        <a href="users.php" class="rounded-xl border border-[var(--border-subtle)] px-4 py-2 text-xs">پاک کردن فیلترها</a>
    </div>
</form>

<!-- جدول کاربران اکوسیستم ونوکس -->
<div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
        <div class="flex items-center gap-2">
            <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">فهرست اعضای اکوسیستم</h3>
        </div>
        <span class="text-xs text-[var(--text-muted)] font-mono">صفحه <?= $page; ?> از <?= $totalPages; ?> &bull; کل: <?= number_format($totalRecords); ?></span>
    </div>

    <div class="overflow-x-auto">
        <table class="responsive-admin-table w-full text-xs">
            <thead>
                <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                    <th class="pb-3 font-semibold text-right">کاربر</th>
                    <th class="pb-3 font-semibold text-center">احراز هویت</th>
                    <th class="pb-3 font-semibold text-center">شماره تماس</th>
                    <th class="pb-3 font-semibold text-center">ایمیل</th>
                    <th class="pb-3 font-semibold text-center">کد ملی</th>
                    <th class="pb-3 font-semibold text-center">کیف پول (تومان)</th>
                    <th class="pb-3 font-semibold text-center">وضعیت</th>
                    <th class="pb-3 font-semibold text-center">تاریخ عضویت</th>
                    <th class="pb-3 font-semibold text-left">عملیات</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if (empty($usersList)): ?>
                    <tr>
                        <td colspan="9" class="py-10 text-center text-[var(--text-muted)]">
                            <?= $loadFailed ? 'فهرست کاربران در دسترس نیست.' : 'کاربری مطابق این فیلترها یافت نشد.'; ?>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($usersList as $u): ?>
                        <tr>
                            <td data-column="کاربر" class="py-3 text-right align-middle">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-8 h-8 rounded-xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] font-bold text-xs flex items-center justify-center text-[var(--text-primary)] shrink-0">
                                        <?= htmlspecialchars(mb_substr($u['display_name'] ?: $u['username'], 0, 1, 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                    <div>
                                        <a href="user_detail.php?id=<?= $u['id']; ?>" class="font-bold text-[var(--text-primary)] hover:text-[var(--accent-vivid)] block"><?= htmlspecialchars($u['display_name'] ?: $u['username'], ENT_QUOTES, 'UTF-8'); ?></a>
                                        <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                </div>
                            </td>

                            <td data-column="احراز هویت" data-detail class="py-3 text-center align-middle">
                                <?php if (!empty($u['is_verified'])): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">وریفای‌شده</span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 inline-flex items-center justify-center">ثبت‌نام عادی</span>
                                <?php endif; ?>
                            </td>

                            <td data-column="شماره تماس" data-detail class="py-3 text-center align-middle font-mono text-[var(--text-secondary)]">
                                <?= htmlspecialchars($u['phone'] ?: '—', ENT_QUOTES, 'UTF-8'); ?>
                            </td>

                            <td data-column="ایمیل" data-detail class="py-3 text-center align-middle font-mono text-[var(--text-secondary)]">
                                <?= htmlspecialchars($u['email'] ?: '—', ENT_QUOTES, 'UTF-8'); ?>
                            </td>

                            <td data-column="کد ملی" data-detail class="py-3 text-center align-middle font-mono text-[var(--text-secondary)]">
                                <?= htmlspecialchars($u['national_id'] ?: '—', ENT_QUOTES, 'UTF-8'); ?>
                            </td>

                            <td data-column="کیف پول (تومان)" data-detail class="py-3 text-center align-middle font-mono font-bold text-[var(--text-primary)]">
                                <?= $canViewFinance ? number_format(intdiv((int)($u['balance_irr'] ?? 0), 10)) : '—'; ?>
                            </td>

                            <td data-column="وضعیت" class="py-3 text-center align-middle">
                                <?php if ($u['status'] === 'active'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">فعال</span>
                                <?php elseif ($u['status'] === 'suspended'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600">معلق</span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-600 inline-flex items-center justify-center">مسدود</span>
                                <?php endif; ?>
                            </td>

                            <td data-column="تاریخ عضویت" data-detail class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                <?= date('Y/m/d', strtotime($u['created_at'])); ?>
                            </td>

                            <td data-column="عملیات" class="py-3 text-left align-middle">
                                <div class="flex flex-wrap items-center justify-end gap-1.5">
                                    <a href="user_detail.php?id=<?= $u['id']; ?>" class="inline-flex items-center min-h-11 px-2.5 py-1.5 rounded-xl bg-[var(--accent-vivid-soft)] text-[var(--accent-vivid)] hover:bg-[var(--accent-vivid)] hover:text-white font-bold text-xs transition-colors" title="پرونده و تاریخچه">
                                        پرونده
                                    </a>
                                    
                                    <button type="button" onclick='showUserDetails(<?= json_encode($u, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)' class="px-2.5 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)] text-xs font-semibold hover:border-[var(--accent-vivid)]">
                                        سریع
                                    </button>

                                    <?php if ($canManageUsers): ?>
                                        <form method="POST" action="users.php" onsubmit="return confirm('آیا از تغییر وضعیت مسدودسازی این کاربر مطمئن هستید؟');" class="inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= $u['id']; ?>">
                                            <?php if ($u['status'] === 'active'): ?>
                                                <button type="submit" class="px-2 py-1.5 rounded-xl bg-red-500/10 text-red-500 hover:bg-red-500 hover:text-white text-xs font-bold transition-colors">
                                                    مسدود
                                                </button>
                                            <?php else: ?>
                                                <button type="submit" class="px-2 py-1.5 rounded-xl bg-emerald-500/10 text-emerald-600 hover:bg-emerald-600 hover:text-white text-xs font-bold transition-colors">
                                                    رفع مسدودی
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                    <?php endif; ?>
                                </div>

                                <button type="button" class="row-details-toggle" aria-expanded="false">نمایش جزئیات</button>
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
                    <a href="<?= $usersUrl(['p' => $page - 1]); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">قبلی</a>
                <?php endif; ?>

                <?php 
                    $startP = max(1, $page - 2);
                    $endP = min($totalPages, $page + 2);
                    for ($i = $startP; $i <= $endP; $i++): 
                ?>
                    <a href="<?= $usersUrl(['p' => $i]); ?>" class="w-8 h-8 rounded-xl flex items-center justify-center font-bold <?= $i === $page ? 'bg-[var(--accent-vivid)] text-white' : 'border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                        <?= $i; ?>
                    </a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?= $usersUrl(['p' => $page + 1]); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">بعدی</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- ============================================================= -->
<!-- مودال نمایش سریع جزئیات کاربر                                    -->
<!-- ============================================================= -->
<dialog class="modal-box" id="userDetailsModal" aria-labelledby="userDetailsModalTitle">
        <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)] mb-4">
            <h3 id="userDetailsModalTitle" class="text-sm font-bold text-[var(--text-primary)]">پرونده و مشخصات کامل کاربر</h3>
            <button type="button" onclick="closeModal('userDetailsModal')" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>

        <div id="userDetailsBody" class="space-y-4">
            <!-- با جاوااسکریپت پر می‌شود -->
        </div>

        <div class="flex items-center justify-between pt-4 border-t border-[var(--border-subtle)] mt-5" id="userDetailsFooter">
            <button type="button" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]" onclick="closeModal('userDetailsModal')">بستن</button>
        </div>
</dialog>

<!-- ============================================================= -->
<!-- مودال افزودن کاربر جدید                                         -->
<!-- ============================================================= -->
<dialog class="modal-box" id="createUserModal" aria-labelledby="createUserModalTitle">
        <form method="POST" action="users.php" autocomplete="off" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="create_user">

            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <h3 id="createUserModalTitle" class="text-sm font-bold text-[var(--text-primary)]">ثبت کاربر جدید در هسته مرکزی</h3>
                <button type="button" onclick="closeModal('createUserModal')" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3 text-xs">
                <div>
                    <label for="createUsername" class="block font-bold text-[var(--text-secondary)] mb-1">نام کاربری یکتا *</label>
                    <input type="text" id="createUsername" name="username" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="مثال: kasra_client" required autofocus>
                </div>

                <div>
                    <label for="create-display_name" class="block font-bold text-[var(--text-secondary)] mb-1">نام و نام خانوادگی نمایشی</label>
                    <input type="text" name="display_name" id="create-display_name" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="مثال: کسری باقری">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="create-phone" class="block font-bold text-[var(--text-secondary)] mb-1">شماره موبایل</label>
                        <input type="text" name="phone" id="create-phone" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="09120000000">
                    </div>
                    <div>
                        <label for="create-email" class="block font-bold text-[var(--text-secondary)] mb-1">ایمیل</label>
                        <input type="email" name="email" id="create-email" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="client@example.com">
                    </div>
                </div>

                <div>
                    <label for="create-password" class="block font-bold text-[var(--text-secondary)] mb-1">رمز عبور کاربر</label>
                    <input type="password" name="password" id="create-password" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" autocomplete="new-password" minlength="6" required>
                </div>

                <div class="p-3.5 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] space-y-2">
                    <label class="flex items-center gap-2 cursor-pointer font-bold text-[var(--text-primary)]">
                        <input type="checkbox" name="is_verified" value="1" id="createIsVerified" onchange="toggleVerifiedFields(this.checked)" class="rounded">
                        <span>کاربر وریفای‌شده (احراز هویت کامل)</span>
                    </label>

                    <div id="verifiedFields" class="hidden space-y-2 pt-2 border-t border-[var(--border-subtle)]">
                        <div>
                            <label for="create-national_id" class="block font-bold text-[var(--text-secondary)] mb-1">کد ملی (۱۰ رقمی)</label>
                            <input type="text" name="national_id" id="create-national_id" class="w-full p-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-card)] text-[var(--text-primary)]" placeholder="0012345678">
                        </div>
                        <div>
                            <label for="create-address" class="block font-bold text-[var(--text-secondary)] mb-1">آدرس پستی</label>
                            <textarea name="address" id="create-address" class="w-full p-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-card)] text-[var(--text-primary)]" rows="2" placeholder="استان، شهر، خیابان..."></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-[var(--border-subtle)]">
                <button type="button" onclick="closeModal('createUserModal')" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]">انصراف</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">ایجاد کاربر ←</button>
            </div>
        </form>
</dialog>

<script>
    function toggleVerifiedFields(isChecked) {
        document.getElementById('verifiedFields').classList.toggle('hidden', !isChecked);
    }

    function showUserDetails(user) {
        const safe = (value) => {
            const node = document.createElement('span');
            node.textContent = String(value ?? '');
            return node.innerHTML;
        };
        const isVer = user.is_verified == 1;
        const balanceText = Object.hasOwn(user, 'balance_irr')
            ? Math.floor(Number(user.balance_irr || 0) / 10).toLocaleString() + ' تومان' : '—';

        let html = `
            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] font-bold text-sm flex items-center justify-center text-[var(--text-primary)]">
                        ${safe((user.display_name || user.username).substring(0, 1))}
                    </div>
                    <div>
                        <h4 class="font-bold text-sm text-[var(--text-primary)]">${safe(user.display_name || user.username)}</h4>
                        <span class="text-xs text-[var(--text-muted)] font-mono">@${safe(user.username)} &bull; شناسه: #${Number(user.id)}</span>
                    </div>
                </div>
                <div>
                    ${isVer ? '<span class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-500/10 text-emerald-600">وریفای‌شده</span>' : '<span class="px-2.5 py-1 rounded-full text-xs font-bold bg-amber-500/10 text-amber-600">ثبت‌نام عادی</span>'}
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3 text-xs">
                <div class="p-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)]">
                    <span class="text-[11px] text-[var(--text-muted)] block mb-1">شماره تماس</span>
                    <span class="font-bold font-mono text-[var(--text-primary)]">${safe(user.phone || 'ثبت نشده')}</span>
                </div>
                <div class="p-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)]">
                    <span class="text-[11px] text-[var(--text-muted)] block mb-1">ایمیل</span>
                    <span class="font-bold font-mono text-[var(--text-primary)]">${safe(user.email || 'ثبت نشده')}</span>
                </div>
                <div class="p-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)]">
                    <span class="text-[11px] text-[var(--text-muted)] block mb-1">کد ملی</span>
                    <span class="font-bold font-mono text-[var(--text-primary)]">${safe(user.national_id || 'ثبت نشده')}</span>
                </div>
                <div class="p-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)]">
                    <span class="text-[11px] text-[var(--text-muted)] block mb-1">موجودی کیف پول</span>
                    <span class="font-black font-mono text-sm text-[var(--text-primary)]">${balanceText}</span>
                </div>
            </div>

            <div class="p-3 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] text-xs">
                <span class="text-[11px] text-[var(--text-muted)] block mb-1">آدرس پستی</span>
                <span class="text-[var(--text-secondary)] leading-relaxed">${safe(user.address || 'آدرسی توسط کاربر ثبت نشده است.')}</span>
            </div>

            <div class="text-[11px] text-[var(--text-muted)] font-mono">
                UUID: <code>${safe(user.uuid)}</code> &bull; تاریخ ثبت: ${safe(user.created_at)}
            </div>
        `;

        let footerHtml = `
            <a href="finance.php?wallet_user_id=${Number(user.id)}" class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold shadow-sm">
                شارژ یا کسر کیف پول ←
            </a>
            <button type="button" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]" onclick="closeModal('userDetailsModal')">بستن</button>
        `;

        document.getElementById('userDetailsBody').innerHTML = html;
        document.getElementById('userDetailsFooter').innerHTML = footerHtml;
        openModal('userDetailsModal');
    }
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
