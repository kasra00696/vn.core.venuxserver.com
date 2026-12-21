<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/account_security.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$pdo = getDBConnection();
$user = resumeCoreBrowserSession($pdo, '', '', '')['user'] ?? null;
if (!$user) {
    header('Location: /user_login.php?continue=account', true, 303);
    exit;
}

startSecureSession();
$id = (int)$user['id'];
$error = '';
$message = $_SESSION['core_account_message'] ?? '';
unset($_SESSION['core_account_message']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            throw new DomainException('فرم منقضی شده است. دوباره تلاش کنید.');
        }
        if (($_POST['action'] ?? '') === 'logout') {
            endCoreBrowserSession($pdo);
            unset($_SESSION['core_contact'],$_SESSION['backup_codes'],$_SESSION['core_factor_setup']);
            header('Location: /user_login.php', true, 303);
            exit;
        }
        $_SESSION['core_account_message'] = coreAccountWrite($pdo, $user, $_POST);
        header('Location: /account.php', true, 303);
        exit;
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Core account update failed: ' . $e->getCode());
        $error = $e instanceof PDOException && $e->getCode() === '23000'
            ? 'راه تماس انتخاب‌شده در دسترس نیست.' : 'تغییر حساب انجام نشد. دوباره تلاش کنید.';
    }
}

$lookup = $pdo->prepare('SELECT email, email_verified_at, phone, phone_verified_at FROM users WHERE id = ?');
$lookup->execute([$id]);
$contact = $lookup->fetch() ?: [];
$lookup = $pdo->prepare('SELECT session_hash, os, browser, last_used_at FROM user_browser_sessions
    WHERE user_id = ? AND expires_at > NOW() ORDER BY last_used_at DESC');
$lookup->execute([$id]);
$sessions = $lookup->fetchAll();
$pending = $_SESSION['core_contact'] ?? [];
$backup = $_SESSION['backup_codes'] ?? [];
unset($_SESSION['backup_codes']);
$factorEnabled = coreUserFactor($pdo,$id) !== null;
$setup = $_SESSION['core_factor_setup'] ?? [];
if (!$factorEnabled && isset($_GET['setup_factor']) && (($setup['hash'] ?? '')!==coreBrowserSessionHash() || ($setup['until'] ?? 0)<time())) {
    $setup = $_SESSION['core_factor_setup'] = ['hash'=>coreBrowserSessionHash(),'secret'=>random_bytes(20),'until'=>time()+600];
}
$services = $pdo->prepare("SELECT a.client_id,MAX(t.last_used_at) last_used,COUNT(*) total
    FROM sso_access a JOIN user_tokens t ON t.id=a.token_id
    WHERE t.user_id=? AND t.expires_at>NOW() GROUP BY a.client_id");
$services->execute([$id]);
$history = $pdo->prepare('SELECT action,status,created_at FROM user_activity_logs WHERE user_id=? ORDER BY id DESC LIMIT 10');
$history->execute([$id]);
$csrf = generateCsrfToken();
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
require __DIR__ . '/includes/public_theme.php';
?>
<!doctype html>
<html lang="fa" dir="rtl" class="<?= $themeClass ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>حساب ونوکس</title>
    <link rel="stylesheet" href="/assets/css/tailwind.css">
    <link rel="stylesheet" href="/assets/css/style.css">
    <script defer src="/assets/js/app.js"></script>
    <link rel="stylesheet" href="/assets/css/core-ui.css">
</head>
<body class="bg-[var(--bg-base)] text-[var(--text-primary)]">
<main class="max-w-3xl mx-auto p-5 space-y-6">
    <nav class="flex flex-wrap gap-4" aria-label="حساب">
        <a href="/user_wallet.php">کیف پول و رسیدها</a>
        <a href="#security-sessions">نشست‌ها</a>
        <button type="button" class="btn-theme-toggle" aria-label="تغییر تم"><?= getVenuxThemeToggleSvg($isDarkTheme) ?></button>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <button type="submit" name="action" value="logout">خروج از همهٔ سایت‌ها و دستگاه‌ها</button>
        </form>
    </nav>
    <header class="vn-identity">
        <small dir="ltr">VENUX ID</small>
        <h1 class="text-2xl font-bold">حساب <?= $escape($user['display_name'] ?: $user['username']) ?></h1>
        <div class="vn-row"><a href="#security-sessions"><?= count($sessions) ?> نشست فعال</a>
        <a href="#factor">ورود دومرحله‌ای · <?= $factorEnabled?'فعال':'غیرفعال' ?></a></div>
    </header>
    <?php if ($error): ?><p role="alert" class="p-3 rounded-xl border border-red-500"><?= $escape($error) ?></p><?php endif; ?>
    <?php if ($message): ?><p role="status" class="p-3 rounded-xl border border-emerald-500"><?= $escape($message) ?></p><?php endif; ?>
    <section class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-5 space-y-4">
        <h2 class="text-lg font-bold">راه‌های تماس و بازیابی</h2>
        <?php foreach (['email' => 'ایمیل', 'phone' => 'شماره موبایل'] as $field => $label): ?>
            <form method="post" class="space-y-2">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <input type="hidden" name="field" value="<?= $escape($field) ?>">
                <label class="block"><?= $label ?> · <?= !empty($contact[$field . '_verified_at']) ? 'تأییدشده' : 'تأییدنشده' ?>
                    <input class="block rounded border p-2 bg-transparent" type="<?= $field === 'email' ? 'email' : 'tel' ?>" dir="ltr"
                        name="destination" autocomplete="<?= $field === 'email' ? 'email' : 'tel' ?>" value="<?= $escape($contact[$field] ?? '') ?>" required>
                </label>
                <label class="block">رمز فعلی <input class="block rounded border p-2 bg-transparent" type="password" name="password" autocomplete="current-password" required></label>
                <button class="rounded-xl border px-4 py-2" type="submit" name="action" value="request_contact">دریافت کد تأیید <?= $label ?></button>
            </form>
        <?php endforeach; ?>
        <?php if (($pending['id'] ?? null) === $id && ($pending['expires'] ?? 0) > time()): ?>
            <form method="post" class="space-y-2">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <label class="block">کد فرستاده‌شده به <bdi><?= $escape($pending['destination']) ?></bdi>
                    <input class="block rounded border p-2 bg-transparent" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                </label>
                <button class="rounded-xl border px-4 py-2" type="submit" name="action" value="verify_contact">تأیید و ذخیره</button>
            </form>
        <?php endif; ?>
    </section>
    <section class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-5 space-y-3">
        <h2 class="text-lg font-bold">تغییر رمز</h2>
        <p>با تغییر رمز، نشست‌های دیگر بسته می‌شوند.</p>
        <form method="post" class="space-y-2">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <label class="block">رمز فعلی <input class="block rounded border p-2 bg-transparent" type="password" name="password" autocomplete="current-password" required></label>
            <label class="block">رمز جدید <input class="block rounded border p-2 bg-transparent" type="password" name="new_password" autocomplete="new-password" minlength="6" required></label>
            <label class="block">تکرار رمز جدید <input class="block rounded border p-2 bg-transparent" type="password" name="repeat_password" autocomplete="new-password" minlength="6" required></label>
            <button class="rounded-xl border px-4 py-2" type="submit" name="action" value="change_password">تغییر رمز</button>
        </form>
    </section>
    <section id="security-sessions" class="rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-card)] p-5 space-y-3">
        <h2 class="text-lg font-bold">دستگاه‌ها و نشست‌ها</h2>
        <p>با خروج، همهٔ نشست‌ها و توکن‌های ورود در تمام سایت‌ها و دستگاه‌ها باطل می‌شوند.</p>
        <?php foreach ($services as $service): ?>
            <div class="vn-row"><bdi><?= $escape($service['client_id']) ?></bdi>
                <span><?= (int)$service['total'] ?> توکن فعال</span>
                <bdi><?= $escape($service['last_used'] ?? 'هنوز استفاده نشده') ?></bdi>
            </div>
        <?php endforeach; ?>
        <?php foreach ($sessions as $session): ?>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border-subtle)] py-2">
                <span><?= $escape($session['browser']) ?> · <?= $escape($session['os']) ?> · <bdi><?= $escape($session['last_used_at']) ?></bdi></span>
                <?php if ($session['session_hash'] === coreBrowserSessionHash()): ?><span>این مرورگر</span>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
    <section class="vn-panel">
        <?php $keys = $pdo->prepare('SELECT COUNT(*) FROM sso_passkeys WHERE user_id=?'); $keys->execute([$id]); ?>
        <h2>کلیدهای عبور · <?= (int)$keys->fetchColumn() ?></h2>
        <form method="post" class="vn-grid">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <label>رمز فعلی<input type="password" class="vn-field" name="password" autocomplete="current-password"></label>
            <?php if ($factorEnabled): ?><label>کد دومرحله‌ای<input class="vn-field" name="otp" autocomplete="one-time-code"></label><?php endif ?>
            <button type="button" hidden data-passkey="create">افزودن کلید عبور</button>
            <button type="button" hidden data-passkey="remove">حذف همهٔ کلیدهای عبور</button>
            <span role="status"></span>
        </form>
        <script src="/assets/passkey.js" defer></script>
    </section>
    <section class="vn-panel" id="factor">
        <h2>ورود دومرحله‌ای · <?= $factorEnabled?'فعال':'غیرفعال' ?></h2>
        <?php if (($backup['until'] ?? 0)>time() && $backup['browser']===coreBrowserSessionHash()): ?>
            <p>کدهای بازیابی فقط همین بار نمایش داده می‌شوند. هر کد را می‌توانید یک بار به جای کد برنامه وارد کنید.</p>
            <?php foreach ($backup['codes'] as $value): ?><p><code dir="ltr"><?= $escape($value) ?></code></p><?php endforeach ?>
        <?php endif ?>
        <?php if (!$factorEnabled && !isset($_GET['setup_factor'])): ?>
            <a href="?setup_factor=1#factor">راه‌اندازی با برنامهٔ رمزساز</a>
        <?php else: ?>
            <?php if (!$factorEnabled): ?>
            <p>این کلید را در برنامهٔ رمزساز وارد کنید و نسخه‌ای امن از آن نگه دارید. برای ورود مستقیم به سرویس‌هایی که فیلد کد ندارند از ورود یکپارچهٔ Core استفاده کنید.</p>
            <code dir="ltr"><?= $escape(coreTotpSetupKey($setup['secret'])) ?></code>
            <?php endif; ?>
            <form method="post" class="vn-grid">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                <label>رمز فعلی<input type="password" class="vn-field" autocomplete="current-password" name="password" required></label>
                <label>کد برنامه یا بازیابی<input class="vn-field" inputmode="text" autocomplete="one-time-code" name="otp" required maxlength="20"></label>
                <?php if ($factorEnabled): ?>
                    <button class="vn-action" name="action" value="recovery_codes">صدور ۸ کد بازیابی یک‌بارمصرف</button>
                <?php endif ?>
                <button class="vn-action" name="action" value="<?= $factorEnabled?'disable_factor':'enable_factor' ?>"><?= $factorEnabled?'غیرفعال کردن':'فعال کردن' ?></button>
            </form>
        <?php endif; ?>
    </section>
    <section class="vn-panel"><h2>فعالیت‌های اخیر</h2>
        <?php foreach ($history as $event): ?>
            <p class="vn-row"><bdi><?= $escape($event['action']) ?></bdi><span><?= $event['status']==='success'?'موفق':'ناموفق' ?></span><bdi><?= $escape($event['created_at']) ?></bdi></p>
        <?php endforeach; ?>
    </section>
</main>
</body>
</html>
