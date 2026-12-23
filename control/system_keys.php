<?php
define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/system_keys.php';
requireAdminAuth();
$admin = getCurrentAdmin();
if ($admin['role'] !== 'super_admin') {
    http_response_code(403);
    exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
$pdo = getDBConnection();
$adminId = (int)$admin['id'];
$pageTitle = 'کلید مستر سیستم';
$factor = coreAdminFactor($pdo, $adminId);
$secret = null;
$error = '';
$action = null;
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit;
    }

    $action = $_POST['action'] ?? null;
    $keyId = filter_var($_POST['key_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!in_array($action, ['create', 'rotate', 'revoke'], true) || ($action !== 'create' && !$keyId)) {
        http_response_code(400);
        $error = 'درخواست معتبر نیست.';
    } else {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $otp = is_string($_POST['otp'] ?? null) ? $_POST['otp'] : '';
        $check = $pdo->prepare("SELECT password_hash FROM admins WHERE id=? AND role='super_admin' AND status='active'");
        $check->execute([$adminId]);
        $hash = $check->fetchColumn();
        if (!reserveCoreAttempt($pdo, 'system-create', (string)$adminId, 8, 600)
            || !$hash || !password_verify($password, $hash)
            || ($factor && !consumeCoreAdminOtp($pdo, $adminId, $factor, $otp))) {
            http_response_code(403);
            $error = 'تأیید مدیر ناموفق بود یا تعداد تلاش‌ها از حد مجاز گذشته است.';
        } else {
            try {
                $secret = changeSystemMasterKey($pdo, $adminId, $action, $keyId ?: null);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                if ($action === 'revoke') {
                    header('Location: system_keys.php', true, 303);
                    exit;
                }
            } catch (DomainException) {
                http_response_code(409);
                $error = 'وضعیت کلید تغییر کرده است. وضعیت فعلی را در همین صفحه بررسی کنید.';
            } catch (Throwable $failure) {
                coreIncident($pdo, 'control.system-master', $failure);
                http_response_code(503);
                $error = 'ذخیرهٔ تغییرات ممکن نبود. دوباره تلاش کنید.';
            }
        }
    }
}
$master = $pdo->query("SELECT k.id,k.client_id,k.scopes,k.last_used_at,
    a.role,a.status FROM core_system_keys k LEFT JOIN admins a ON a.id=k.owner_id
    WHERE k.active_master=1")->fetch();
$isUsable = $master && $master['role'] === 'super_admin' && $master['status'] === 'active'
    && isset(systemClients()[$master['client_id']]);
$events = $pdo->query('SELECT key_id,operation,user_id,response_code,created_at FROM core_system_audit ORDER BY id DESC LIMIT 30')->fetchAll();
require __DIR__ . '/layout_header.php';
?>
<div class="mx-auto max-w-4xl space-y-4">
    <?php if ($error): ?>
        <p role="alert" class="vn-warning rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-3 text-sm"><?= $escape($error) ?></p>
    <?php endif; ?>

    <?php if ($secret !== null): ?>
        <section class="rounded-2xl border border-[var(--vn-action)] bg-[var(--bg-card)] p-4 sm:p-5" aria-labelledby="issued-key-title">
            <h2 id="issued-key-title" class="mb-1 font-extrabold">کلید مستر آماده است</h2>
            <p class="mb-3 text-sm text-[var(--text-secondary)]">کلید فقط همین یک‌بار نمایش داده می‌شود. آن را در مخزن امن اسرار سرور ذخیره کنید.</p>
            <div class="flex flex-wrap gap-2 sm:flex-nowrap">
                <input id="new-key" dir="ltr" aria-label="کلید مستر جدید" readonly spellcheck="false"
                       class="vn-field min-w-0 flex-1 font-mono text-sm" value="<?= $escape($secret) ?>">
                <button type="button" class="vn-panel-icon px-3 text-sm font-bold" aria-label="کپی کلید مستر"
                        onclick="copyToClipboard(document.getElementById('new-key').value, this)">کپی کلید</button>
            </div>
        </section>
    <?php endif; ?>

    <section class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5" aria-labelledby="master-status">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="master-status" class="text-lg font-extrabold">وضعیت کلید مستر</h2>
            <span class="rounded-full bg-[var(--bg-surface)] px-3 py-1 text-sm font-bold <?= $isUsable ? 'text-[var(--vn-action)]' : 'text-[var(--text-secondary)]' ?>">
                <?= $master ? ($isUsable ? 'فعال' : 'غیرفعال') : 'صادر نشده' ?>
            </span>
        </div>
        <?php if ($master): ?>
            <dl class="my-4 grid gap-2 text-sm sm:grid-cols-3">
                <div class="rounded-xl bg-[var(--bg-surface)] p-3">
                    <dt class="text-[var(--text-secondary)]">شناسه</dt>
                    <dd class="font-bold"><bdi>#<?= (int)$master['id'] ?></bdi></dd>
                </div>
                <div class="rounded-xl bg-[var(--bg-surface)] p-3">
                    <dt class="text-[var(--text-secondary)]">اعتبار</dt>
                    <dd class="font-bold">بدون انقضا</dd>
                </div>
                <div class="rounded-xl bg-[var(--bg-surface)] p-3">
                    <dt class="text-[var(--text-secondary)]">آخرین استفاده</dt>
                    <dd class="font-bold"><bdi><?= $escape($master['last_used_at'] ?? 'هنوز استفاده نشده') ?></bdi></dd>
                </div>
            </dl>
            <?php if ($master['scopes'] !== null): ?>
                <p class="text-sm text-[var(--text-secondary)]">کلید قبلی با دسترسی‌های فعلی حفظ شده است. برای دسترسی کامل مستر، کلید را تعویض کنید.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="mt-2 text-sm text-[var(--text-secondary)]">یک کلید دائمی برای عملیات کیف پول، فاکتور و پرداخت صادر کنید.</p>
        <?php endif; ?>

        <details class="mt-4 border-t border-[var(--border-subtle)] pt-3" <?= !$master || $error ? 'open' : '' ?>>
            <summary class="cursor-pointer rounded-lg py-2 text-sm font-bold"><?= $master ? 'تعویض یا لغو کلید' : 'ایجاد کلید مستر' ?></summary>
            <?php if ($master): ?>
                <p class="mb-3 text-sm text-[var(--text-secondary)]">تعویض، کلید فعلی را بلافاصله لغو می‌کند. پس از تعویض، کلید جدید را در سرویس‌های خود جایگزین کنید.</p>
            <?php endif; ?>
            <form method="post" id="issue-key" class="space-y-3">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <?php if ($master): ?><input type="hidden" name="key_id" value="<?= (int)$master['id'] ?>"><?php endif; ?>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block space-y-1 text-sm font-semibold">
                        <span class="block">رمز فعلی مدیر</span>
                        <input class="vn-field block" dir="ltr" name="password" type="password" required autocomplete="current-password">
                    </label>
                    <?php if ($factor): ?>
                        <label class="block space-y-1 text-sm font-semibold">
                            <span class="block">کد دومرحله‌ای</span>
                            <input class="vn-field block" dir="ltr" name="otp" required inputmode="numeric" autocomplete="one-time-code" maxlength="6">
                        </label>
                    <?php endif; ?>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button class="vn-action sm:w-auto" type="submit" name="action" value="<?= $master ? 'rotate' : 'create' ?>"><?= $master ? 'تعویض کلید' : 'ایجاد کلید مستر' ?></button>
                    <?php if ($master): ?>
                        <button class="vn-action vn-action-danger sm:w-auto" type="submit" name="action" value="revoke"
                                onclick="return confirm('کلید مستر فوراً لغو شود؟')">لغو کلید</button>
                    <?php endif; ?>
                </div>
            </form>
        </details>
    </section>

    <details class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5">
        <summary class="cursor-pointer rounded-lg py-1 font-bold">نمونهٔ استفاده در API</summary>
        <pre dir="ltr" class="mt-3 overflow-x-auto rounded-xl bg-[var(--bg-surface)] p-3 text-xs">POST /api/system.php?resource=wallet
Authorization: System &lt;key&gt;
Content-Type: application/json

{"action":"balance","user_id":125}</pre>
    </details>

    <details class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-4 sm:p-5">
        <summary class="cursor-pointer rounded-lg py-1 font-bold">آخرین درخواست‌ها</summary>
        <?php if ($events): ?>
            <div class="mt-3 overflow-x-auto" tabindex="0" role="region" aria-label="جدول آخرین درخواست‌ها">
                <table class="w-full whitespace-nowrap text-start text-xs">
                    <thead>
                        <tr class="text-[var(--text-secondary)]">
                            <th scope="col" class="p-2 text-start">زمان</th>
                            <th scope="col" class="p-2 text-start">کلید</th>
                            <th scope="col" class="p-2 text-start">عملیات</th>
                            <th scope="col" class="p-2 text-start">کاربر</th>
                            <th scope="col" class="p-2 text-start">HTTP</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[var(--border-subtle)]">
                        <?php foreach ($events as $event): ?>
                            <tr>
                                <td class="p-2"><bdi><?= $escape($event['created_at']) ?></bdi></td>
                                <td class="p-2"><?= (int)$event['key_id'] ?></td>
                                <td class="p-2"><bdi><?= $escape($event['operation']) ?></bdi></td>
                                <td class="p-2"><?= $escape($event['user_id'] ?? '—') ?></td>
                                <td class="p-2"><?= $escape($event['response_code'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="mt-2 text-sm text-[var(--text-secondary)]">هنوز درخواستی ثبت نشده است.</p>
        <?php endif; ?>
    </details>
</div>
<?php require __DIR__ . '/layout_footer.php'; ?>
