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
$pageTitle = 'کلیدهای سیستم · Admin API Key';
$clients = systemClients();
$secret = null;
$error = '';
$escapeKey = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit;
    }
    if (isset($_POST['revoke'])) {
        $pdo->prepare('UPDATE core_system_keys SET revoked_at=NOW(), revoked_by=? WHERE id=? AND revoked_at IS NULL')
            ->execute([$admin['id'], apiPositiveInteger($_POST['revoke'], 'key')]);
        header('Location: system_keys.php', true, 303);
        exit;
    }
    $label = is_string($_POST['label'] ?? null) ? trim($_POST['label']) : '';
    $client = $_POST['client_id'] ?? '';
    $days = filter_var($_POST['days'] ?? null, FILTER_VALIDATE_INT);
    $scopes = $_POST['scopes'] ?? [];
    if ($label === '' || mb_strlen($label) > 80 || !is_string($client) || !isset($clients[$client])
        || !$days || $days < 1 || $days > 365 || !is_array($scopes) || !$scopes
        || array_filter($scopes, static fn($scope) => !in_array($scope, systemScopes(), true))) {
        $error = 'نام، سرویس، مدت اعتبار و حداقل یک مجوز معتبر را وارد کنید.';
    } else {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $otp = is_string($_POST['otp'] ?? null) ? $_POST['otp'] : '';
        $check = $pdo->prepare('SELECT password_hash FROM admins WHERE id=?');
        $check->execute([$admin['id']]);
        $factor = coreAdminFactor($pdo, (int)$admin['id']);
        if (!reserveCoreAttempt($pdo, 'system-create', (string)$admin['id'], 8, 600)
            || !password_verify($password, $check->fetchColumn())
            || ($factor && !consumeCoreAdminOtp($pdo, (int)$admin['id'], $factor, $otp))) {
            $error = 'تأیید مدیر ناموفق بود یا تعداد تلاش‌ها از حد مجاز گذشته است.';
        } else {
            $secret = 'vns_' . bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO core_system_keys (owner_id,label,client_id,digest,scopes,expires_at)
                VALUES (?,?,?,?,?,DATE_ADD(NOW(), INTERVAL ? DAY))')
                ->execute([$admin['id'], $label, $client, hash('sha256', $secret), json_encode(array_values(array_unique($scopes))), $days]);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }
}
$keys = $pdo->query("SELECT k.id,k.label,k.client_id,k.expires_at,k.last_used_at,k.revoked_at,k.scopes,
    k.expires_at<=NOW() expired, a.username, a.role, a.status FROM core_system_keys k
    LEFT JOIN admins a ON a.id=k.owner_id ORDER BY k.id DESC")->fetchAll();
$events = $pdo->query('SELECT key_id,operation,user_id,response_code,created_at FROM core_system_audit ORDER BY id DESC LIMIT 30')->fetchAll();
require __DIR__ . '/layout_header.php';
?>
<section class="space-y-5 text-sm">
    <h1 class="text-xl font-bold">مدیریت کلیدهای سیستم</h1>
    <?php if ($error): ?><p role="alert" class="text-red-600"><?= $escapeKey($error) ?></p><?php endif; ?>
    <?php if ($secret): ?>
    <div class="rounded-2xl p-4 border border-emerald-500 space-y-3">
        <strong>کلید ساخته شد. همین حالا آن را در محل امن ذخیره کنید. فقط یک‌بار نمایش داده می‌شود.</strong>
        <input id="new-key" dir="ltr" aria-label="کلید جدید" readonly class="w-full p-3 font-mono bg-[var(--bg-surface)]" value="<?= $escapeKey($secret) ?>" onclick="this.select()">
    </div>
    <?php endif; ?>
    <form method="post" id="issue-key" class="p-5 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] space-y-4">
        <input type="hidden" name="csrf_token" value="<?= $escapeKey($csrfToken) ?>">
        <h2 class="font-bold">ساخت کلید جدید</h2>
        <div class="grid gap-4 md:grid-cols-3">
            <label>نام کلید<input required name="label" maxlength="80" class="w-full p-2 rounded-xl border bg-[var(--bg-surface)]"></label>
            <label>سرویس<select name="client_id" class="w-full p-2 rounded-xl border bg-[var(--bg-surface)]" dir="ltr">
                <?php foreach ($clients as $id => $settings): ?><option><?= $escapeKey($id) ?></option><?php endforeach; ?>
            </select></label>
            <label>اعتبار به روز<input name="days" type="number" min="1" max="365" required value="30" class="w-full p-2 rounded-xl border bg-[var(--bg-surface)]"></label>
        </div>
        <p>مجوزهای واریز و برداشت روی همهٔ کیف پول‌های فعال عمل می‌کنند. کلید را فقط روی سرور نگه دارید.</p>
        <p>برای کارهای داخلی از system.admin استفاده کنید. با انتخاب یک سرویس، رسیدها، فاکتورها و شناسه‌های تکراری همان سرویس مبنا قرار می‌گیرند. مجوزهای کلید را جداگانه انتخاب کنید.</p>
        <?php foreach (SYSTEM_ACTIONS as $group => $actions): ?>
        <fieldset class="flex flex-wrap gap-4 p-3 rounded-xl border border-[var(--border-subtle)]" dir="ltr">
            <legend class="font-bold"><?= $escapeKey($group) ?></legend>
            <?php foreach ($actions as $action): ?>
            <label><input type="checkbox" name="scopes[]" value="<?= $group . '.' . $action ?>"> <?= $action ?></label>
            <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>
        <div class="grid gap-4 md:grid-cols-2">
            <label>رمز فعلی مدیر<input name="password" type="password" required autocomplete="current-password" class="w-full p-2 rounded-xl border bg-[var(--bg-surface)]"></label>
            <?php if (coreAdminFactor($pdo, (int)$admin['id'])): ?>
            <label>کد دومرحله‌ای<input name="otp" required autocomplete="one-time-code" class="w-full p-2 rounded-xl border bg-[var(--bg-surface)]"></label>
            <?php endif; ?>
        </div>
        <button class="p-3 rounded-xl bg-[var(--accent-vivid)] text-white font-bold">ایجاد کلید</button>
    </form>
    <details class="p-4 rounded-2xl border border-[var(--border-subtle)]">
        <summary class="cursor-pointer font-bold">نمونهٔ استعلام موجودی</summary>
        <pre dir="ltr" class="overflow-x-auto text-xs p-3">POST /api/system.php?resource=wallet
Authorization: System &lt;key&gt;
Content-Type: application/json

{"action":"balance","user_id":125}</pre>
    </details>
    <h2 class="font-bold">کلیدهای صادرشده</h2>
    <?php if (!$keys): ?><p>هنوز کلیدی صادر نشده است.</p><?php endif; ?>
    <?php foreach ($keys as $key):
        $state = $key['revoked_at'] ? 'لغوشده' : ($key['expired'] ? 'منقضی' : 'فعال');
        if ($state === 'فعال' && ($key['role'] !== 'super_admin' || $key['status'] !== 'active' || !isset($clients[$key['client_id']]))) $state = 'غیرفعال';
    ?>
    <article class="p-4 rounded-2xl border border-[var(--border-subtle)] space-y-2">
        <strong>#<?= $key['id'] ?> · <?= $escapeKey($key['label']) ?> · <?= $state ?></strong>
        <p><?= $escapeKey($key['username']) ?> · <?= $escapeKey($key['client_id']) ?> · انقضا <?= $key['expires_at'] ?> · آخرین استفاده <?= $key['last_used_at'] ?? '—' ?></p>
        <p dir="ltr" class="text-xs break-all"><?= $escapeKey(implode(', ', json_decode($key['scopes'], true))) ?></p>
        <?php if (!$key['revoked_at'] && !$key['expired']): ?>
        <form method="post" onsubmit="return confirm('این کلید فوراً لغو شود؟')">
            <input type="hidden" name="csrf_token" value="<?= $escapeKey($csrfToken) ?>">
            <button class="text-red-600 font-bold" name="revoke" value="<?= $key['id'] ?>">لغو کلید</button>
        </form>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
    <h2 class="font-bold">آخرین درخواست‌ها</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-xs whitespace-nowrap">
            <thead><tr><th>زمان</th><th>کلید</th><th>عملیات</th><th>کاربر درخواستی</th><th>HTTP</th></tr></thead>
            <tbody><?php foreach ($events as $event): ?>
                <tr class="text-center"><td class="p-2"><?= $event['created_at'] ?></td><td><?= $event['key_id'] ?></td><td><?= $escapeKey($event['operation']) ?></td><td><?= $event['user_id'] ?? '—' ?></td><td><?= $event['response_code'] ?? '—' ?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
    </div>
</section>
<?php require __DIR__ . '/layout_footer.php'; ?>
