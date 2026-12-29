<?php
/**
 * Venux Core v2.6 - Dedicated User Management, Financial History & Activity Logs
 * پرونده جامع، مدیریت مشخصات، تاریخچه مالی و لاگ‌های امنیتی کاربر
 * سازگار با استانداردهای دیزاین‌سیستم ونوکس ۲.۶، بدون ایموجی متنی، کارت تیتانیوم ابسیدین
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/display.php';
require_once __DIR__ . '/data_status.php';
requireAdminPermission('users.view');

$pdo = getDBConnection();
$userId = (int)($_GET['id'] ?? 0);

if ($userId <= 0) {
    header('Location: users.php?err=user_not_found');
    exit;
}

$canManageUsers = hasAdminPermission('users.manage');
$canViewFinance = hasAdminPermission('finance.view');
$canManageFinance = $canViewFinance && hasAdminPermission('finance.manage');

// -------------------------------------------------------------
// پردازش عملیات ویرایش پروفایل، تغییر رمز و لغو نشست‌ها
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageUsers) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header("Location: user_detail.php?id={$userId}&err=csrf_error");
        exit;
    }
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $displayName = trim($_POST['display_name'] ?? '');
        $phone       = corePhone($_POST['phone'] ?? '') ?: null;
        $email       = trim($_POST['email'] ?? '') ?: null;
        $nationalId  = trim($_POST['national_id'] ?? '') ?: null;
        $address     = trim($_POST['address'] ?? '') ?: null;
        $isVerified  = !empty($_POST['is_verified']) ? 1 : 0;
        $status      = $_POST['status'] ?? 'active';

        if (!in_array($status, ['active', 'suspended', 'banned'], true)
            || ($phone !== null && !preg_match('/^09[0-9]{9}$/D', $phone))
            || ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            http_response_code(400);
            exit;
        }
        try {
            $pdo->beginTransaction();
            $original = $pdo->prepare('SELECT phone, email FROM users WHERE id = ? FOR UPDATE');
            $original->execute([$userId]);
            $contact = $original->fetch();
            if (!$contact) {
                $pdo->rollBack();
                header('Location: users.php?err=user_not_found', true, 303);
                exit;
            }
            $phoneChanged = $contact['phone'] !== $phone;
            $emailChanged = $contact['email'] !== $email;
            $stmt = $pdo->prepare("
                UPDATE users 
                SET phone_verified_at = IF(?, NULL, phone_verified_at), email_verified_at = IF(?, NULL, email_verified_at),
                    display_name = ?, phone = ?, email = ?, national_id = ?, address = ?, is_verified = ?, status = ?
                WHERE id = ?
            ");
            $stmt->execute([(int)$phoneChanged, (int)$emailChanged, $displayName, $phone, $email, $nationalId, $address, $isVerified, $status, $userId]);
            if ($status !== 'active') {
                revokeCoreUserTokens($pdo, $userId);
            }
            if ($status !== 'active' || $phoneChanged || $emailChanged) {
                invalidateCorePasswordResets($pdo, $userId);
            }
            $pdo->commit();

            header("Location: user_detail.php?id={$userId}&msg=user_updated");
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errMessage = 'خطا در به‌روزرسانی مشخصات کاربر';
            if ($e->getCode() == 23000 || strpos($e->getMessage(), 'Duplicate entry') !== false) {
                $errMessage = 'خطا: شماره تماس، ایمیل یا کدملی وارد شده قبلاً برای کاربر دیگری ثبت شده است.';
            }
            header("Location: user_detail.php?id={$userId}&err=" . urlencode($errMessage));
            exit;
        }
    }

    if ($action === 'change_password') {
        $newPass = $_POST['new_password'] ?? '';
        if (coreValidPassword($newPass)) {
            try {
                $pdo->beginTransaction();
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$hash, $userId]);
                revokeCoreUserTokens($pdo, $userId);
                invalidateCorePasswordResets($pdo, $userId);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin password change: ' . $e->getMessage());
                header("Location: user_detail.php?id={$userId}&err=password_change_failed");
                exit;
            }
            
            // ثبت در لاگ امنیتی
            require_once __DIR__ . '/../includes/client_auth.php';
            logUserActivity($pdo, $userId, 'password_change', 'success', "رمز عبور توسط مدیر سیستم به‌روزرسانی شد.");

            header("Location: user_detail.php?id={$userId}&msg=password_changed");
            exit;
        }
    }

    // لغو فوری کلیه نشست‌ها و توکن‌های کاربر (Global Instant Ban / Session Kill)
    if ($action === 'revoke_all_tokens') {
        $pdo->beginTransaction();
        try {
            revokeCoreUserTokens($pdo, $userId);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('User session revocation: ' . $e->getMessage());
            header("Location: user_detail.php?id={$userId}&err=session_revocation_failed");
            exit;
        }
        
        require_once __DIR__ . '/../includes/client_auth.php';
        logUserActivity($pdo, $userId, 'session_kill', 'success', "تمامی توکن‌ها و نشست‌های فعال کاربر توسط مدیر ابطال شد.");

        header("Location: user_detail.php?id={$userId}&msg=sessions_killed");
        exit;
    }
}

// دریافت مشخصات کامل کاربر و کیف پول
$stmt = $pdo->prepare("
    SELECT u.*, w.balance_irr as balance_irr, w.id as wallet_id
    FROM users u
    LEFT JOIN wallets w ON u.id = w.user_id
    WHERE u.id = ?
");
$stmt->execute([$userId]);
$user = $stmt->fetch();

if (!$user) {
    header('Location: users.php?err=user_not_found');
    exit;
}

$pageTitle = 'پرونده کاربر: ' . ($user['display_name'] ?: $user['username']);
require_once __DIR__ . '/layout_header.php';

$walletId = (int)($user['wallet_id'] ?? 0);

// آمار مالی کاربر به تومان
$userBalanceToman = $user['balance_irr'] === null ? null : intdiv((int)$user['balance_irr'], 10);
$userDepositsToman = null;
$userPurchasesToman = null;
if ($canViewFinance && $walletId > 0) {
    try {
        $s1 = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM wallet_transactions WHERE wallet_id = ? AND type IN ('gateway_deposit','deposit')");
        $s1->execute([$walletId]);
        $userDepositsToman = (int)($s1->fetchColumn() / 10);

        $s2 = $pdo->prepare("SELECT COALESCE(ABS(SUM(amount)), 0) FROM wallet_transactions WHERE wallet_id = ? AND amount < 0 AND type IN ('service_purchase','market_purchase','withdraw')");
        $s2->execute([$walletId]);
        $userPurchasesToman = (int)($s2->fetchColumn() / 10);
    } catch (Exception $e) {
        $userDepositsToman = null;
        $userPurchasesToman = null;
    }
}

// دریافت تراکنش‌های کاربر
$transactions = [];
if ($canViewFinance && $walletId > 0) {
    $userTxList = $pdo->prepare("
        SELECT t.*, a.username as admin_operator
        FROM wallet_transactions t
        LEFT JOIN admins a ON t.created_by_admin_id = a.id
        WHERE t.wallet_id = ?
        ORDER BY t.id DESC
        LIMIT 30
    ");
    $userTxList->execute([$walletId]);
    $transactions = $userTxList->fetchAll();
}

// دریافت لاگ‌های امنیتی
$logsStmt = $pdo->prepare("
    SELECT * FROM user_activity_logs 
    WHERE user_id = ? 
    ORDER BY id DESC 
    LIMIT 50
");
$logsStmt->execute([$userId]);
$activityLogs = $logsStmt->fetchAll();

$sessionsStmt = $pdo->prepare("SELECT os, browser, device_type, created_at, last_used_at, expires_at,
    TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age_minutes
    FROM user_browser_sessions
    WHERE user_id = ? AND expires_at > NOW()
    ORDER BY last_used_at DESC");
$sessionsStmt->execute([$userId]);
$browserSessions = $user['status'] === 'active' ? $sessionsStmt->fetchAll() : [];
?>

<!-- هدر کارت هویت کاربر -->
<div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        
        <div class="flex items-center gap-4">
            <div class="w-14 h-14 rounded-2xl bg-[var(--accent-vivid-soft)] text-[var(--accent-vivid)] border border-[var(--border-subtle)] font-black text-xl flex items-center justify-center shrink-0">
                <?= mb_substr($user['display_name'] ?: $user['username'], 0, 1, 'UTF-8'); ?>
            </div>
            <div>
                <div class="flex items-center gap-2.5 flex-wrap">
                    <h2 class="text-lg font-black text-[var(--text-primary)]">
                        <?= htmlspecialchars($user['display_name'] ?: $user['username'], ENT_QUOTES, 'UTF-8'); ?>
                    </h2>
                    <?php if ($user['is_verified']): ?>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600">وریفای‌شده</span>
                    <?php else: ?>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600">ثبت‌نام عادی</span>
                    <?php endif; ?>

                    <?php if ($user['status'] === 'active'): ?>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600">فعال</span>
                    <?php else: ?>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-600">مسدود</span>
                    <?php endif; ?>
                </div>

                <div class="text-xs text-[var(--text-muted)] flex items-center gap-3 mt-1 flex-wrap font-mono">
                    <span>@<?= htmlspecialchars($user['username']); ?></span>
                    <span>شناسه: #<?= $user['id']; ?></span>
                    <span>عضویت: <?= date('Y/m/d', strtotime($user['created_at'])); ?></span>
                </div>
            </div>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <?php if (!empty($user['phone']) && hasAdminPermission('sms.send')): ?>
                <a href="sms.php?user_id=<?= $user['id']; ?>&q=<?= urlencode($user['phone']); ?>" class="px-3.5 py-2 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-semibold text-[var(--text-secondary)] hover:text-[var(--text-primary)] flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
                    <span>ارسال پیامک</span>
                </a>
            <?php endif; ?>

            <?php if ($canManageFinance): ?>
                <a href="finance.php?wallet_user_id=<?= $user['id']; ?>" class="px-3.5 py-2 rounded-2xl bg-[var(--accent-vivid)] text-white text-xs font-bold shadow-sm hover:opacity-90 flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"></path></svg>
                    <span>شارژ یا کسر کیف پول</span>
                </a>
            <?php endif; ?>

            <?php if ($canManageUsers): ?>
                <form method="POST" action="user_detail.php?id=<?= $user['id']; ?>" onsubmit="return confirm('آیا از ابطال تمامی نشست‌ها و توکن‌های فعال کاربر اطمینان دارید؟');" class="inline">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="revoke_all_tokens">
                    <button type="submit" class="px-3.5 py-2 rounded-2xl bg-red-500/10 text-red-500 hover:bg-red-500 hover:text-white text-xs font-bold transition-colors flex items-center gap-1.5" title="ابطال نشست‌های فعال">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636"></path></svg>
                        <span>ابطال نشست‌ها</span>
                    </button>
                </form>
            <?php endif; ?>
        </div>

    </div>
</div>

<!-- ============================================================ -->
<!-- کارت‌های شاخص مالی کاربر: قانون کارت تیتانیوم ابسیدین          -->
<!-- ============================================================ -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">

    <?php if ($canViewFinance): ?>
    <!-- کارت انحصاری تیتانیوم ابسیدین (The Obsidian Titanium Rule) -->
    <div class="p-5 rounded-3xl bg-[#0C1527] text-white flex flex-col justify-between shadow-xl border border-slate-700/50 relative overflow-hidden">
        <div class="absolute -top-10 -left-10 w-28 h-28 bg-blue-500/20 rounded-full blur-2xl pointer-events-none"></div>

        <div>
            <div class="flex items-center justify-between mb-3">
                <span class="text-xs font-semibold text-slate-300">موجودی کیف پول کاربر</span>
                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-500/25 text-blue-300 border border-blue-400/30 font-mono">
                    تومان
                </span>
            </div>

            <div class="my-2">
                <span class="text-2xl sm:text-3xl font-black tracking-tight text-white font-mono block">
                    <?= controlMetric($userBalanceToman, 'user-finance'); ?>
                </span>
                <span class="text-[11px] text-slate-400 mt-0.5 block">اعتبار در دسترس در هسته</span>
            </div>
        </div>

        <div class="pt-3 border-t border-slate-700/60 flex items-center justify-between text-xs">
            <span class="text-[10px] text-slate-400 font-mono">کیف پول: #<?= $walletId; ?></span>
            <a href="finance.php?wallet_user_id=<?= $user['id']; ?>" class="text-blue-400 font-bold hover:underline">ویرایش تراز ←</a>
        </div>
    </div>

    <!-- مجموع شارژ و واریزی -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">مجموع واریزی‌ها</span>
            <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M7 11l5-5m0 0l5 5m-5-5v12"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-emerald-600 font-mono"><?= controlMetric($userDepositsToman, 'user-finance'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">تومان شارژ تاییدشده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            شارژ مستقیم و درگاه زرین‌پال
        </div>
    </div>

    <!-- خرید از موجودی کیف پول و خدمات -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">مجموع خرید و برداشت</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= controlMetric($userPurchasesToman, 'user-finance'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">تومان خدمات مصرفی</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            مبلغ کسرشده توسط سرویس‌ها
        </div>
    </div>

    <?php endif; ?>
    <!-- لاگ‌های امنیتی -->
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">لاگ‌های امنیتی</span>
            <span class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= count($activityLogs); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">رویداد ثبت‌شده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            <?= count($browserSessions); ?> نشست فعال مرورگر
        </div>
    </div>

</div>

<!-- ستون‌بندی ویرایش و تاریخچه‌ها -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-6">

    <!-- ستون ویرایش مشخصات (Span 5) -->
    <div class="lg:col-span-5 space-y-6">
        
        <!-- فرم ویرایش پروفایل -->
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="pb-3 border-b border-[var(--border-subtle)]">
                <h3 class="text-sm font-bold text-[var(--text-primary)]">ویرایش مشخصات و مدارک</h3>
            </div>

            <form method="POST" action="user_detail.php?id=<?= $user['id']; ?>" autocomplete="off" class="space-y-3 text-xs">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="update_profile">
                <?php if (!$canManageUsers): ?><p>فقط مشاهده</p><?php endif; ?>
                <fieldset class="space-y-3" <?= $canManageUsers ? '' : 'disabled' ?>>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نام و نام خانوادگی نمایشی</label>
                    <input type="text" aria-label="نام نمایشی" name="display_name" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" value="<?= htmlspecialchars($user['display_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">شماره تماس</label>
                    <input type="text" aria-label="شماره تماس" name="phone" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" value="<?= htmlspecialchars($user['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    <?php if (!empty($user['phone'])): ?>
                        <p class="mt-1 text-[var(--text-secondary)]"><?= empty($user['phone_verified_at']) ? 'شماره برای بازیابی رمز تأیید نشده است.' : 'شماره برای بازیابی رمز تأیید شده است.' ?></p>
                    <?php endif; ?>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">آدرس ایمیل</label>
                    <input type="email" aria-label="ایمیل" name="email" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" value="<?= htmlspecialchars($user['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">کد ملی</label>
                    <input type="text" aria-label="کد ملی" name="national_id" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" value="<?= htmlspecialchars($user['national_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">آدرس پستی احرازشده</label>
                    <textarea aria-label="نشانی" name="address" rows="2" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]"><?= htmlspecialchars($user['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">وضعیت حساب کاربری</label>
                    <select aria-label="وضعیت حساب" name="status" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]">
                        <option value="active" <?= $user['status'] === 'active' ? 'selected' : ''; ?>>فعال (Active)</option>
                        <option value="suspended" <?= $user['status'] === 'suspended' ? 'selected' : ''; ?>>معلق (Suspended)</option>
                        <option value="banned" <?= $user['status'] === 'banned' ? 'selected' : ''; ?>>مسدود کامل (Banned)</option>
                    </select>
                </div>

                <div class="p-3.5 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]">
                    <label class="flex items-center gap-2 cursor-pointer font-bold text-[var(--text-primary)]">
                        <input type="checkbox" name="is_verified" value="1" <?= $user['is_verified'] ? 'checked' : ''; ?> class="rounded">
                        <span>تایید هویت رسمی (Verified User)</span>
                    </label>
                </div></fieldset>

                <?php if ($canManageUsers): ?>
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">
                        ذخیره مشخصات کاربر ←
                    </button>
                <?php endif; ?>
            </form>
        </div>

        <!-- تغییر رمز عبور -->
        <?php if ($canManageUsers): ?>
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="pb-3 border-b border-[var(--border-subtle)]">
                <h3 class="text-sm font-bold text-[var(--text-primary)]">تغییر رمز عبور کاربر</h3>
            </div>
            <form method="POST" action="user_detail.php?id=<?= $user['id']; ?>" class="space-y-3 text-xs">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="change_password">
                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">رمز عبور جدید</label>
                    <input type="password" aria-label="رمز جدید" name="new_password" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)]" placeholder="حداقل ۶ کاراکتر" required>
                </div>
                <button type="submit" class="w-full py-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-bold hover:bg-[var(--border-subtle)]">
                    ثبت رمز جدید ←
                </button>
            </form>
        </div>
        <?php endif; ?>

    </div>

    <!-- ستون تاریخچه‌ها و لاگ‌ها (Span 7) -->
    <div class="lg:col-span-7 space-y-6">

        <section class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <h3 class="text-sm font-bold text-[var(--text-primary)]">نشست‌های فعال مرورگر</h3>
            <?php if (!$browserSessions): ?>
                <p class="text-xs text-[var(--text-muted)]">این کاربر نشست فعال مرورگر ندارد.</p>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-xs text-right">
                        <thead class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                            <tr>
                                <th scope="col" class="p-2">دستگاه و مرورگر</th>
                                <th scope="col" class="p-2">شروع نشست</th>
                                <th scope="col" class="p-2">مدت نشست</th>
                                <th scope="col" class="p-2">آخرین استفاده از Core</th>
                                <th scope="col" class="p-2">انقضا</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[var(--border-subtle)]">
                            <?php foreach ($browserSessions as $session): ?>
                                <?php
                                $minutes = max(0, (int)$session['age_minutes']);
                                $days = intdiv($minutes, 1440);
                                $hours = intdiv($minutes % 1440, 60);
                                ?>
                                <tr>
                                    <td class="p-2 whitespace-nowrap">
                                        <bdi><?= htmlspecialchars($session['os'] . ' / ' . $session['browser']); ?></bdi>
                                        <div class="text-[var(--text-muted)]"><?= htmlspecialchars($session['device_type']); ?></div>
                                    </td>
                                    <td class="p-2 whitespace-nowrap"><bdi><?= htmlspecialchars($session['created_at']); ?></bdi></td>
                                    <td class="p-2 whitespace-nowrap">
                                        <?php if ($days): ?><?= $days; ?> روز و <?php endif; ?>
                                        <?php if ($days || $hours): ?><?= $hours; ?> ساعت<?php else: ?><?= $minutes; ?> دقیقه<?php endif; ?>
                                    </td>
                                    <td class="p-2 whitespace-nowrap"><bdi><?= htmlspecialchars($session['last_used_at']); ?></bdi></td>
                                    <td class="p-2 whitespace-nowrap"><bdi><?= htmlspecialchars($session['expires_at']); ?></bdi></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- لاگ‌های امنیتی کلاینت -->
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                    <h3 class="text-sm font-bold text-[var(--text-primary)]">لاگ‌های امنیتی نشست و دستگاه</h3>
                </div>
                <span class="text-xs text-[var(--text-muted)] font-mono">آخرین ۵۰ رویداد</span>
            </div>

            <div class="overflow-x-auto max-h-80 overflow-y-auto">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                            <th class="pb-2.5 font-semibold text-center">رویداد</th>
                            <th class="pb-2.5 font-semibold text-center">آی‌پی (IP)</th>
                            <th class="pb-2.5 font-semibold text-center">سیستم‌عامل / مرورگر</th>
                            <th class="pb-2.5 font-semibold text-center">وضعیت</th>
                            <th class="pb-2.5 font-semibold text-center">زمان</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border-subtle)] font-mono">
                        <?php if (empty($activityLogs)): ?>
                            <tr><td colspan="5" class="py-6 text-center text-[var(--text-muted)]">هیچ لاگی ثبت نشده است.</td></tr>
                        <?php else: ?>
                            <?php foreach ($activityLogs as $log): ?>
                                <tr>
                                    <td class="py-2.5 text-center align-middle">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-[var(--bg-surface)] text-[var(--text-primary)] border border-[var(--border-subtle)] inline-flex items-center justify-center">
                                            <?= htmlspecialchars($log['action']); ?>
                                        </span>
                                    </td>
                                    <td class="py-2.5 text-center align-middle text-[var(--text-secondary)]"><?= htmlspecialchars($log['ip_address']); ?></td>
                                    <td class="py-2.5 text-center align-middle text-[var(--text-secondary)]"><?= htmlspecialchars($log['os'] ?: 'OS'); ?> / <?= htmlspecialchars($log['browser'] ?: 'Browser'); ?></td>
                                    <td class="py-2.5 text-center align-middle">
                                        <?php if ($log['status'] === 'success'): ?>
                                            <span class="text-emerald-600 font-bold">موفق</span>
                                        <?php else: ?>
                                            <span class="text-red-500 font-bold">ناموفق</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-2.5 text-center align-middle text-[10px] text-[var(--text-muted)]">
                                        <?= date('m/d H:i', strtotime($log['created_at'])); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ($canViewFinance): ?>
        <!-- تاریخچه تراکنش‌های کیف پول (Ledger) -->
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <div class="flex items-center gap-2">
                    <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
                    <h3 class="text-sm font-bold text-[var(--text-primary)]">دفترکل تراکنش‌های کیف پول</h3>
                </div>
                <span class="text-xs text-[var(--text-muted)] font-mono">Immutable Ledger</span>
            </div>

            <div class="overflow-x-auto max-h-80 overflow-y-auto">
                <table class="w-full text-xs">
                    <thead>
                        <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                            <th class="pb-2.5 font-semibold text-right">شناسه / منبع</th>
                            <th class="pb-2.5 font-semibold text-center">مبلغ (تومان)</th>
                            <th class="pb-2.5 font-semibold text-center">تراز بعد</th>
                            <th class="pb-2.5 font-semibold text-center">زمان</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border-subtle)]">
                        <?php if (empty($transactions)): ?>
                            <tr><td colspan="4" class="py-6 text-center text-[var(--text-muted)]">هیچ تراکنشی یافت نشد.</td></tr>
                        <?php else: ?>
                            <?php foreach ($transactions as $t): ?>
                                <tr>
                                    <td class="py-2.5 text-right align-middle">
                                        <span class="font-bold text-[var(--text-primary)] block font-mono"><?= htmlspecialchars($t['reference_id'] ?: ('#TX-' . $t['id'])); ?></span>
                                        <span class="text-[10px] text-[var(--text-muted)]"><?= htmlspecialchars($t['description'] ?: $t['type']); ?></span>
                                    </td>
                                    <td class="py-2.5 text-center align-middle font-mono font-bold">
                                        <?php 
                                            $tAmountToman = (int)($t['amount'] / 10);
                                            if ($t['amount'] >= 0): 
                                        ?>
                                            <span class="text-emerald-600">+<?= number_format($tAmountToman); ?></span>
                                        <?php else: ?>
                                            <span class="text-red-500"><?= number_format($tAmountToman); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="py-2.5 text-center align-middle font-mono text-[var(--text-secondary)]">
                                        <?= number_format((int)($t['balance_after'] / 10)); ?>
                                    </td>
                                    <td class="py-2.5 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                        <?= date('Y/m/d H:i', strtotime($t['created_at'])); ?>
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

</div>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
