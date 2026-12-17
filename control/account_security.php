<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';
requireAdminAuth('../login.php');

header('Cache-Control: no-store');
$pdo = getDBConnection();
$admin = getCurrentAdmin();
$id = (int)$admin['id'];
$factor = coreAdminFactor($pdo, $id);
$error = '';
if (!$factor && (!is_array($_SESSION['admin_totp_setup'] ?? null)
    || ($_SESSION['admin_totp_setup']['expires'] ?? 0) <= time())) {
    $_SESSION['admin_totp_setup'] = ['secret' => random_bytes(20), 'expires' => time() + 600];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    $code = $_POST['code'] ?? '';
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '') || !is_string($password) || !is_string($code)
        || !reserveCoreAttempt($pdo, 'admin-factor', (string)$id, 8, 600)) {
        $error = 'درخواست معتبر نیست. صفحه را تازه‌سازی کنید یا کمی بعد دوباره تلاش کنید.';
    } else {
        $check = $pdo->prepare("SELECT password_hash FROM admins WHERE id = ? AND status = 'active'");
        $check->execute([$id]);
        $hash = $check->fetchColumn();
        if (!$hash || !password_verify($password, $hash)) {
            $error = 'رمز فعلی یا کد برنامهٔ احراز هویت نادرست است.';
        } elseif ($factor) {
            if (consumeCoreAdminOtp($pdo, $id, $factor, $code)) {
                $pdo->prepare('DELETE FROM admin_second_factors WHERE admin_id = ? AND secret = ?')
                    ->execute([$id, $factor['secret']]);
            } else {
                $error = 'رمز فعلی یا کد برنامهٔ احراز هویت نادرست است.';
            }
        } else {
            $secret = $_SESSION['admin_totp_setup']['secret'];
            $step = coreTotpStep($secret, $code);
            if ($step === null) {
                $error = 'رمز فعلی یا کد برنامهٔ احراز هویت نادرست است.';
            } else {
                $pdo->prepare('INSERT IGNORE INTO admin_second_factors (admin_id, secret, last_step) VALUES (?, ?, ?)')
                    ->execute([$id, $secret, $step]);
            }
        }

        if ($error === '') {
            unset($_SESSION['admin_totp_setup']);
            clearCoreAttempts($pdo, 'admin-factor', (string)$id);
            header('Location: account_security.php', true, 303);
            exit;
        }
    }
}
$pageTitle = 'امنیت حساب مدیر';
require __DIR__ . '/layout_header.php';
?>
<section class="vn-panel vn-account-security max-w-2xl space-y-4" aria-labelledby="admin-factor-title">
    <header class="flex flex-wrap items-center justify-between gap-2">
        <h1 id="admin-factor-title" class="text-xl font-bold">ورود دومرحله‌ای مدیر</h1>
        <p class="rounded-full border border-[var(--border-subtle)] bg-[var(--bg-surface)] px-3 py-1 font-semibold <?= $factor ? 'vn-factor-enabled' : 'vn-warning' ?>">
            وضعیت <?= $factor ? 'فعال' : 'غیرفعال' ?>
        </p>
    </header>
    <?php if ($error): ?>
        <p class="vn-warning rounded-xl border border-[var(--border-subtle)] p-3" role="alert"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>
    <?php if (!$factor): ?>
        <div class="space-y-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] p-3">
            <p>در برنامهٔ احراز هویت یک حساب مبتنی بر زمان بسازید و کلید زیر را وارد کنید.</p>
            <code dir="ltr" class="rounded-xl bg-[var(--bg-card)] font-bold"><?= htmlspecialchars(coreTotpSetupKey($_SESSION['admin_totp_setup']['secret'])) ?></code>
        </div>
    <?php else: ?>
        <p class="text-[var(--text-secondary)]">برای غیرفعال‌کردن ورود دومرحله‌ای، رمز فعلی و کد برنامهٔ احراز هویت را وارد کنید.</p>
    <?php endif; ?>
    <form method="post" class="space-y-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <div class="grid gap-4 sm:grid-cols-2">
            <label class="block space-y-1">
                <span class="block font-semibold">رمز فعلی</span>
                <input class="vn-field block" dir="ltr" type="password" name="password" autocomplete="current-password" required>
            </label>
            <label class="block space-y-1">
                <span class="block font-semibold">کد ۶ رقمی برنامه</span>
                <input class="vn-field block" name="code" inputmode="numeric" dir="ltr" autocomplete="one-time-code" maxlength="6" required>
            </label>
        </div>
        <button class="vn-action <?= $factor ? 'vn-action-danger' : '' ?>" type="submit"><?= $factor ? 'غیرفعال‌کردن ورود دومرحله‌ای' : 'فعال‌کردن ورود دومرحله‌ای' ?></button>
    </form>
</section>
<?php require __DIR__ . '/layout_footer.php'; ?>
