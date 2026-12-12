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
<section class="max-w-2xl space-y-4">
    <h1 class="text-xl font-bold">ورود دومرحله‌ای مدیر</h1>
    <p>وضعیت: <?= $factor ? 'فعال' : 'غیرفعال' ?></p>
    <?php if ($error): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if (!$factor): ?>
        <p>در برنامهٔ احراز هویت یک حساب مبتنی بر زمان بسازید و این کلید را وارد کنید:</p>
        <p><code dir="ltr" class="break-words"><?= htmlspecialchars(coreTotpSetupKey($_SESSION['admin_totp_setup']['secret'])) ?></code></p>
    <?php endif; ?>
    <form method="post" class="space-y-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <label class="block">رمز فعلی <input class="block rounded border p-2 bg-transparent" type="password" name="password" autocomplete="current-password" required></label>
        <label class="block">کد برنامه <input class="block rounded border p-2 bg-transparent" name="code" inputmode="numeric" dir="ltr" autocomplete="one-time-code" maxlength="6" required></label>
        <button class="rounded-xl border px-4 py-2" type="submit"><?= $factor ? 'غیرفعال‌کردن ورود دومرحله‌ای' : 'فعال‌کردن ورود دومرحله‌ای' ?></button>
    </form>
</section>
<?php require __DIR__ . '/layout_footer.php'; ?>
