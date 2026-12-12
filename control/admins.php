<?php
/**
 * Venux Core v2.6 - Admins Management & Granular Permissions
 * مدیریت کامل مدیران و تخصیص تفکیک‌شده سطوح دسترسی
 * بدون ایموجی متنی، پالت دوگانه ونوکس، آیکون‌های وکتور خطی
 */

define('VENUX_CORE', true);
$pageTitle = 'مدیریت مدیران و پرمیشن‌ها';
require_once __DIR__ . '/../includes/auth.php';
requireAdminPermission('admins.view');
$currentAdmin = getCurrentAdmin();

$pdo = getDBConnection();
$canManageAdmins = hasAdminPermission('admins.manage');
$availablePermissions = getAllAvailablePermissions();

// -------------------------------------------------------------
// پردازش عملیات مدیران (ایجاد، ویرایش، تعلیق و حذف)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageAdmins) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: admins.php?err=csrf_error');
        exit;
    }
    $action = $_POST['action'] ?? '';
    $isSuperAdmin = $currentAdmin['role'] === 'super_admin';
    $assignedRole = $_POST['role'] ?? 'custom';
    $assignedPermissions = is_array($_POST['permissions'] ?? null)
        ? array_values(array_intersect(array_keys($availablePermissions), $_POST['permissions'])) : [];
    if (!in_array($assignedRole, ['super_admin', 'finance_manager', 'support_agent', 'server_operator', 'custom'], true)) {
        header('Location: admins.php?err=invalid_data');
        exit;
    }
    $myPermissions = json_decode($currentAdmin['permissions'] ?? '[]', true) ?: [];
    if (!$isSuperAdmin && in_array($action, ['create_admin', 'edit_admin'], true)
        && ($assignedRole === 'super_admin' || array_diff($assignedPermissions, $myPermissions))) {
        http_response_code(403);
        exit;
    }
    if (!$isSuperAdmin && in_array($action, ['edit_admin', 'toggle_status', 'delete_admin'], true)) {
        $targetStmt = $pdo->prepare('SELECT role, permissions FROM admins WHERE id = ?');
        $targetStmt->execute([(int)($_POST['admin_id'] ?? 0)]);
        $target = $targetStmt->fetch();
        if (!$target || $target['role'] === 'super_admin'
            || array_diff(json_decode($target['permissions'] ?? '[]', true) ?: [], $myPermissions)) {
            http_response_code(403);
            exit;
        }
    }

    if ($action === 'create_admin') {
        $username    = trim($_POST['username'] ?? '');
        $email       = trim($_POST['email'] ?? '');
        $displayName = trim($_POST['display_name'] ?? '');
        $password    = $_POST['password'] ?? '';
        $role        = $assignedRole;
        $perms       = $assignedPermissions;

        if (empty($username) || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            header('Location: admins.php?err=invalid_data');
            exit;
        }

        if ($role === 'super_admin') {
            $perms = ['*'];
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        try {
            $stmt = $pdo->prepare("
                INSERT INTO admins (username, email, password_hash, display_name, role, permissions, status)
                VALUES (:u, :e, :p, :d, :r, :perms, 'active')
            ");
            $stmt->execute([
                ':u'     => $username,
                ':e'     => $email,
                ':p'     => $passwordHash,
                ':d'     => $displayName ?: $username,
                ':r'     => $role,
                ':perms' => json_encode($perms)
            ]);
            header('Location: admins.php?msg=admin_created');
            exit;
        } catch (PDOException $e) {
            header('Location: admins.php?err=' . urlencode('خطا در ایجاد مدیر: ' . $e->getMessage()));
            exit;
        }
    }

    if ($action === 'edit_admin') {
        $adminId     = (int)($_POST['admin_id'] ?? 0);
        $displayName = trim($_POST['display_name'] ?? '');
        $email       = trim($_POST['email'] ?? '');
        $password    = $_POST['password'] ?? '';
        $role        = $assignedRole;
        $perms       = $assignedPermissions;

        if ($adminId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || ($password !== '' && (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")))
            || ($adminId === (int)$currentAdmin['id'] && $isSuperAdmin && $role !== 'super_admin')) {
            header('Location: admins.php?err=invalid_data');
            exit;
        }

        if ($role === 'super_admin') {
            $perms = ['*'];
        }

        try {
            if (!empty($password)) {
                $passwordHash = password_hash($password, PASSWORD_BCRYPT);
                $stmt = $pdo->prepare("
                    UPDATE admins 
                    SET display_name = :d, email = :e, role = :r, permissions = :p, password_hash = :pass 
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':d'    => $displayName,
                    ':e'    => $email,
                    ':r'    => $role,
                    ':p'    => json_encode($perms),
                    ':pass' => $passwordHash,
                    ':id'   => $adminId
                ]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE admins 
                    SET display_name = :d, email = :e, role = :r, permissions = :p 
                    WHERE id = :id
                ");
                $stmt->execute([
                    ':d'    => $displayName,
                    ':e'    => $email,
                    ':r'    => $role,
                    ':p'    => json_encode($perms),
                    ':id'   => $adminId
                ]);
            }

            header('Location: admins.php?msg=admin_updated');
            exit;
        } catch (PDOException $e) {
            header('Location: admins.php?err=' . urlencode($e->getMessage()));
            exit;
        }
    }

    if ($action === 'toggle_status') {
        $adminId = (int)($_POST['admin_id'] ?? 0);
        if ($adminId === (int)$currentAdmin['id']) {
            header('Location: admins.php?err=cannot_delete_self');
            exit;
        }

        $stmt = $pdo->prepare("SELECT status FROM admins WHERE id = ?");
        $stmt->execute([$adminId]);
        $status = $stmt->fetchColumn();

        if ($status) {
            $newStatus = ($status === 'active') ? 'suspended' : 'active';
            $up = $pdo->prepare("UPDATE admins SET status = ? WHERE id = ?");
            $up->execute([$newStatus, $adminId]);
            header('Location: admins.php?msg=admin_toggled');
            exit;
        }
    }

    if ($action === 'delete_admin') {
        $adminId = (int)($_POST['admin_id'] ?? 0);
        if ($adminId === (int)$currentAdmin['id']) {
            header('Location: admins.php?err=cannot_delete_self');
            exit;
        }

        $del = $pdo->prepare("DELETE FROM admins WHERE id = ?");
        $del->execute([$adminId]);
        header('Location: admins.php?msg=admin_deleted');
        exit;
    }
}

// لیست تمام مدیران
$adminsList = $pdo->query("SELECT id, username, email, display_name, role, permissions, status,
    last_login_at, last_login_ip, created_at FROM admins ORDER BY id ASC")->fetchAll();
require_once __DIR__ . '/layout_header.php';
?>

<!-- هدر و دکمه افزودن مدیر -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">مدیریت مدیران و سطوح دسترسی (RBAC)</h2>
        <p class="text-xs text-[var(--text-secondary)]">تخصیص نقش‌ها، پرمیشن‌های اتمیک و مدیریت اعضای تیم فنی اکوسیستم ونوکس</p>
    </div>

    <?php if ($canManageAdmins): ?>
        <button type="button" onclick="openModal('createAdminModal')" class="px-4 py-2.5 rounded-2xl bg-[var(--accent-vivid)] text-white text-xs font-bold shadow-sm hover:opacity-90 flex items-center gap-2 self-start sm:self-auto">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 4v16m8-8H4"></path></svg>
            <span>افزودن مدیر جدید</span>
        </button>
    <?php endif; ?>
</div>

<!-- جدول مدیران -->
<div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
        <div class="flex items-center gap-2">
            <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">فهرست مدیران سیستم</h3>
        </div>
        <span class="text-xs text-[var(--text-muted)] font-mono">تعداد: <?= count($adminsList); ?> مدیر</span>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-xs">
            <thead>
                <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                    <th class="pb-3 font-semibold text-right">مدیر</th>
                    <th class="pb-3 font-semibold text-center">ایمیل رسمی</th>
                    <th class="pb-3 font-semibold text-center">نقش سازمانی</th>
                    <th class="pb-3 font-semibold text-right">سطوح دسترسی (Permissions)</th>
                    <th class="pb-3 font-semibold text-center">وضعیت</th>
                    <th class="pb-3 font-semibold text-center">آخرین ورود</th>
                    <?php if ($canManageAdmins): ?>
                        <th class="pb-3 font-semibold text-left">عملیات</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php foreach ($adminsList as $adm): ?>
                    <?php 
                        $admPerms = json_decode($adm['permissions'] ?? '[]', true) ?: [];
                        $isSuper = ($adm['role'] === 'super_admin' || in_array('*', $admPerms, true));
                    ?>
                    <tr>
                        <td class="py-3 text-right align-middle">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-xl bg-slate-900 text-white font-bold text-xs flex items-center justify-center shrink-0">
                                    <?= mb_substr($adm['display_name'] ?: $adm['username'], 0, 1, 'UTF-8'); ?>
                                </div>
                                <div>
                                    <span class="font-bold text-[var(--text-primary)] block"><?= htmlspecialchars($adm['display_name'] ?: $adm['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($adm['username'], ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                            </div>
                        </td>

                        <td class="py-3 text-center align-middle font-mono text-[var(--text-secondary)]">
                            <?= htmlspecialchars($adm['email'], ENT_QUOTES, 'UTF-8'); ?>
                        </td>

                        <td class="py-3 text-center align-middle">
                            <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold bg-[var(--accent-vivid-soft)] text-[var(--accent-vivid)] font-mono inline-flex items-center justify-center">
                                <?= htmlspecialchars(strtoupper($adm['role']), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                        </td>

                        <td class="py-3 text-right align-middle">
                            <div class="flex flex-wrap gap-1 max-w-xs">
                                <?php if ($isSuper): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">دسترسی کامل (Super Admin)</span>
                                <?php elseif (empty($admPerms)): ?>
                                    <span class="text-[10px] text-[var(--text-muted)]">بدون پرمیشن</span>
                                <?php else: ?>
                                    <?php foreach ($admPerms as $p): ?>
                                        <?php if (isset($availablePermissions[$p])): ?>
                                            <span class="px-2 py-0.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[10px] text-[var(--text-secondary)] font-mono inline-flex items-center justify-center" title="<?= htmlspecialchars($availablePermissions[$p]['title']); ?>">
                                                <?= htmlspecialchars($p); ?>
                                            </span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        </td>

                        <td class="py-3 text-center align-middle">
                            <?php if ($adm['status'] === 'active'): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">فعال</span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 inline-flex items-center justify-center">معلق</span>
                            <?php endif; ?>
                        </td>

                        <td class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                            <?= $adm['last_login_at'] ? date('Y/m/d H:i', strtotime($adm['last_login_at'])) : 'هنوز وارد نشده'; ?>
                        </td>

                        <?php if ($canManageAdmins): ?>
                        <td class="py-3 text-left align-middle">
                            <div class="flex items-center justify-end gap-1.5">
                                <button 
                                    type="button" 
                                    class="px-2.5 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-semibold hover:border-[var(--accent-vivid)]"
                                    onclick='editAdmin(<?= json_encode($adm, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'
                                >
                                    ویرایش
                                </button>

                                <?php if ((int)$adm['id'] !== (int)$currentAdmin['id']): ?>
                                    <form method="POST" action="admins.php" onsubmit="return confirm('آیا از تغییر وضعیت این مدیر اطمینان دارید؟');" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="admin_id" value="<?= $adm['id']; ?>">
                                        <button type="submit" class="px-2.5 py-1.5 rounded-xl bg-amber-500/10 text-amber-600 hover:bg-amber-500 hover:text-white text-xs font-bold transition-colors">
                                            <?= $adm['status'] === 'active' ? 'تعلیق' : 'فعال‌سازی'; ?>
                                        </button>
                                    </form>

                                    <form method="POST" action="admins.php" onsubmit="return confirm('آیا از حذف کامل این مدیر مطمئن هستید؟ این عملیات غیرقابل بازگشت است.');" class="inline">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="delete_admin">
                                        <input type="hidden" name="admin_id" value="<?= $adm['id']; ?>">
                                        <button type="submit" class="px-2.5 py-1.5 rounded-xl bg-red-500/10 text-red-500 hover:bg-red-500 hover:text-white text-xs font-bold transition-colors">
                                            حذف
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ============================================================= -->
<!-- مودال افزودن مدیر جدید                                          -->
<!-- ============================================================= -->
<dialog class="modal-box" id="createAdminModal" aria-labelledby="createAdminModalTitle">
        <form method="POST" action="admins.php" autocomplete="off" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="create_admin">

            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <h3 id="createAdminModalTitle" class="text-sm font-bold text-[var(--text-primary)]">افزودن مدیر جدید به هسته ونوکس</h3>
                <button type="button" onclick="closeModal('createAdminModal')" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3 text-xs">
                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نام کاربری ورود (Username) *</label>
                    <input type="text" name="username" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="مثال: support_ali" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">ایمیل رسمی *</label>
                    <input type="email" name="email" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="ali@venuxserver.com" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نام نمایشی مدیر *</label>
                    <input type="text" name="display_name" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="علی محمدی" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">رمز عبور ورود *</label>
                    <input type="password" name="password" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="حداقل ۱۲ بایت" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نقش سازمانی (Role)</label>
                    <select name="role" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none" id="createRoleSelect" onchange="syncRolePermissions('create')">
                        <option value="custom">سفارشی (تخصیص دستی پرمیشن‌ها)</option>
                        <option value="super_admin">مدیر ارشد (Super Admin - دسترسی کامل)</option>
                        <option value="finance_manager">مدیر مالی (Finance Manager)</option>
                        <option value="support_agent">پشتیبان (Support Agent)</option>
                        <option value="server_operator">مدیر فنی و سرور (Server Operator)</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">تخصیص سطوح دسترسی (Permissions)</label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-48 overflow-y-auto p-2 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]">
                        <?php foreach ($availablePermissions as $slug => $perm): ?>
                            <label class="flex items-start gap-2 p-2 rounded-xl hover:bg-[var(--bg-card)] cursor-pointer">
                                <input type="checkbox" name="permissions[]" value="<?= $slug; ?>" class="perm-checkbox-create mt-0.5 rounded">
                                <div>
                                    <span class="font-bold text-[var(--text-primary)] block"><?= htmlspecialchars($perm['title']); ?></span>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono"><?= htmlspecialchars($slug); ?></span>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-[var(--border-subtle)]">
                <button type="button" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]" onclick="closeModal('createAdminModal')">انصراف</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">ایجاد مدیر ←</button>
            </div>
        </form>
</dialog>

<!-- ============================================================= -->
<!-- مودال ویرایش مدیر                                              -->
<!-- ============================================================= -->
<dialog class="modal-box" id="editAdminModal" aria-labelledby="editAdminModalTitle">
        <form method="POST" action="admins.php" autocomplete="off" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="edit_admin">
            <input type="hidden" name="admin_id" id="editAdminId">

            <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
                <h3 id="editAdminModalTitle" class="text-sm font-bold text-[var(--text-primary)]">ویرایش مشخصات و پرمیشن‌های مدیر</h3>
                <button type="button" onclick="closeModal('editAdminModal')" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>

            <div class="space-y-3 text-xs">
                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نام کاربری (غیرقابل تغییر)</label>
                    <input type="text" id="editUsername" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-muted)] font-mono" disabled>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">ایمیل رسمی</label>
                    <input type="email" name="email" id="editEmail" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نام نمایشی مدیر</label>
                    <input type="text" name="display_name" id="editDisplayName" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">رمز عبور جدید (در صورت نیاز به تغییر)</label>
                    <input type="password" name="password" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="در صورت خالی ماندن بدون تغییر می‌ماند">
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">نقش سازمانی (Role)</label>
                    <select name="role" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] focus:outline-none" id="editRoleSelect">
                        <option value="custom">سفارشی (تخصیص دستی پرمیشن‌ها)</option>
                        <option value="super_admin">مدیر ارشد (Super Admin - دسترسی کامل)</option>
                        <option value="finance_manager">مدیر مالی (Finance Manager)</option>
                        <option value="support_agent">پشتیبان (Support Agent)</option>
                        <option value="server_operator">مدیر فنی و سرور (Server Operator)</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">سطوح دسترسی (Permissions)</label>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-48 overflow-y-auto p-2 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]">
                        <?php foreach ($availablePermissions as $slug => $perm): ?>
                            <label class="flex items-start gap-2 p-2 rounded-xl hover:bg-[var(--bg-card)] cursor-pointer">
                                <input type="checkbox" name="permissions[]" value="<?= $slug; ?>" class="perm-checkbox-edit mt-0.5 rounded" id="edit_perm_<?= str_replace('.', '_', $slug); ?>">
                                <div>
                                    <span class="font-bold text-[var(--text-primary)] block"><?= htmlspecialchars($perm['title']); ?></span>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono"><?= htmlspecialchars($slug); ?></span>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-[var(--border-subtle)]">
                <button type="button" class="px-4 py-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs text-[var(--text-secondary)]" onclick="closeModal('editAdminModal')">انصراف</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">ذخیره تغییرات ←</button>
            </div>
        </form>
</dialog>

<script>
    function syncRolePermissions(prefix) {
        const role = document.getElementById(prefix + 'RoleSelect').value;
        const checkboxes = document.querySelectorAll('.perm-checkbox-' + prefix);
        
        const rolePresets = {
            'super_admin': ['users.view', 'users.manage', 'finance.view', 'finance.manage', 'admins.view', 'admins.manage'],
            'finance_manager': ['finance.view', 'finance.manage', 'users.view'],
            'support_agent': ['users.view', 'finance.view'],
            'server_operator': ['users.view'],
            'custom': []
        };

        if (role !== 'custom') {
            const targetPerms = rolePresets[role] || [];
            checkboxes.forEach(cb => {
                cb.checked = targetPerms.includes(cb.value);
            });
        }
    }

    function editAdmin(adminData) {
        document.getElementById('editAdminId').value = adminData.id;
        document.getElementById('editUsername').value = adminData.username;
        document.getElementById('editEmail').value = adminData.email;
        document.getElementById('editDisplayName').value = adminData.display_name || '';
        document.getElementById('editRoleSelect').value = adminData.role || 'custom';

        document.querySelectorAll('.perm-checkbox-edit').forEach(cb => cb.checked = false);

        let perms = [];
        try {
            perms = JSON.parse(adminData.permissions || '[]');
        } catch(e) {}

        if (adminData.role === 'super_admin' || perms.includes('*')) {
            document.querySelectorAll('.perm-checkbox-edit').forEach(cb => cb.checked = true);
        } else {
            perms.forEach(slug => {
                const cb = document.getElementById('edit_perm_' + slug.replace('.', '_'));
                if (cb) cb.checked = true;
            });
        }

        openModal('editAdminModal');
    }
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
