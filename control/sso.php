<?php
define('VENUX_CORE', true);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/sso_browser_handoff.php';
require_once __DIR__.'/../includes/sso_admin.php';
requireAdminAuth();
$admin = getCurrentAdmin();
if ($admin['role'] !== 'super_admin') {
    http_response_code(403);
    exit;
}
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
if (isset($_GET['download'])) {
    $file = match ($_GET['download']) {
        'guide' => 'SSO_API_FA.md',
        'php' => 'VenuxIdentity.php',
        default => null,
    };
    if (!$file) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="'.$file.'"');
    readfile(__DIR__.'/../docs/'.$file);
    exit;
}
$pdo = getDBConnection();
$pageTitle = 'مدیریت SSO';
$esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$secret = $error = null;
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit;
    }
    try {
        if (isset($_POST['digest'])) {
            $digest = $_POST['digest'];
            if (!is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D',$digest)) throw new DomainException('اثر انگشت نامعتبر است.');
            $inspect = $pdo->prepare("SELECT a.client_id,t.user_id,a.scopes,t.expires_at FROM user_tokens t
                JOIN sso_access a ON a.token_id=t.id JOIN users u ON u.id=t.user_id
                WHERE t.token=? AND t.expires_at>NOW() AND u.status='active'");
            $inspect->execute(['sha256:'.$digest]);
            $inspected = $inspect->fetch() ?: [];
        } else {
            handleSsoAdminUpdate($pdo, $admin, $secret);
        }
    } catch (DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = 'خطای ثبت درخواست · '.coreIncident($pdo,'sso.admin',$e);
    }
}

function handleSsoAdminUpdate(PDO $pdo, array $admin, ?string &$secret): void
{
    $adminId = (int)$admin['id'];
    $check = $pdo->prepare('SELECT password_hash FROM admins WHERE id=?');
    $check->execute([$adminId]);
    $factor = coreAdminFactor($pdo, $adminId);
    if (!reserveCoreAttempt($pdo,'sso-admin',(string)$adminId,12,600)
        || !password_verify($_POST['password'] ?? '', $check->fetchColumn())
        || ($factor && !consumeCoreAdminOtp($pdo,$adminId,$factor,$_POST['otp'] ?? ''))) {
        throw new DomainException('تأیید مدیر ناموفق بود یا سقف تلاش‌ها پر شده است.');
    }
    if (isset($_POST['retry'])) {
        $pdo->prepare('UPDATE sso_deliveries SET attempts=0,due_at=NOW() WHERE id=? AND sent_at IS NULL')
            ->execute([(int)$_POST['retry']]);
    } elseif (isset($_POST['test_hook'])) {
        $pdo->prepare("INSERT INTO sso_deliveries(client_id,subject,event,due_at)
            SELECT client_id,'','test',NOW() FROM sso_services WHERE client_id=? AND webhook<>'' AND enabled=1")
            ->execute([$_POST['test_hook']]);
    } else {
        $secret = saveSsoService($pdo,$_POST,$adminId);
    }
    if (!$secret) {
        header('Location: sso.php?saved=1',true,303);
        exit;
    }
}
$clients = integrationClients();
$edit = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '';
$row = !empty($clients[$edit]['managed']) ? $clients[$edit] : [];
$trace = is_string($_GET['trace'] ?? null) ? trim($_GET['trace']) : '';
$events = $pdo->prepare("SELECT * FROM sso_events WHERE ?='' OR request_id=? OR client_id=? ORDER BY id DESC LIMIT 100");
$events->execute([$trace,$trace,$trace]);
$counts = $pdo->query("SELECT a.client_id,COUNT(*) total FROM sso_access a JOIN user_tokens t ON t.id=a.token_id
    WHERE t.expires_at>NOW() GROUP BY a.client_id")->fetchAll(PDO::FETCH_KEY_PAIR);
$stats = $pdo->query("SELECT COUNT(*) total,SUM(outcome='ok') successes,SUM(outcome='failed' OR outcome='invalid_code') failures,
    SUM(event='logout') logouts FROM sso_events WHERE created_at>NOW()-INTERVAL 1 DAY")->fetch();
$period = (int)($_GET['days'] ?? 7);
if (!in_array($period,[1,7,30],true)) $period = 7;
$offset = $period - 1;
$devices = $pdo->query("SELECT os,browser,device_type,COUNT(*) total FROM user_browser_sessions
    WHERE expires_at>NOW() GROUP BY os,browser,device_type ORDER BY total DESC LIMIT 12");
$online = $pdo->query("SELECT COUNT(DISTINCT user_id) FROM user_browser_sessions
    WHERE expires_at>NOW() AND last_used_at>NOW()-INTERVAL 5 MINUTE")->fetchColumn();
$services = $pdo->query("SELECT client_id,MAX(created_at) seen,COUNT(*) total,SUM(outcome='ok') successes
    FROM sso_events WHERE event IN ('exchange','login') AND created_at>=CURDATE()-INTERVAL $offset DAY
    GROUP BY client_id")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$days = $pdo->query("SELECT DATE(created_at) day,COUNT(*) total,SUM(outcome='ok') successes FROM sso_events
    WHERE event IN ('exchange','login') AND created_at>=CURDATE()-INTERVAL $offset DAY GROUP BY day ORDER BY day")->fetchAll();
require __DIR__.'/layout_header.php';
?>
<style>
.sso {display:grid;min-width:0;gap:16px;font-size:14px;grid-template-columns:minmax(0,1fr)}
.sso section,.sso article {background:var(--bg-surface);border:1px solid var(--border-subtle);border-radius:18px;padding:18px;min-width:0}
.sso h2,.sso h1 {font-weight:800;font-size:17px;margin-bottom:12px}
.sso .cols {display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr))}
.sso input:not([type=checkbox]),.sso textarea,.sso select {width:100%;border:1px solid var(--border-subtle);border-radius:10px;padding:9px;background:var(--bg-surface);color:inherit;min-width:0}
.sso button,.sso a {display:inline-block;padding:8px 14px;border-radius:10px;background:#1d4ed8;color:white}
.sso .line {display:flex;flex-wrap:wrap;gap:12px;align-items:center;padding:10px 0;border-bottom:1px solid var(--border-subtle);overflow-wrap:anywhere}
.sso bdi,.sso pre {white-space:pre-wrap;overflow-wrap:anywhere;min-width:0}
.sso strong {display:block;font-size:24px}
.sso form,.sso details {margin-top:12px}
.sso summary {cursor:pointer;font-weight:bold}
.sso progress {accent-color:#059669;max-width:100%}
</style>
<div class="sso">
<h1>مدیریت ورود یکپارچه</h1>
<div class="line"><a href="?download=guide">دریافت راهنمای اتصال با API</a>
<a href="?download=php">دریافت نمونهٔ PHP</a></div>
<?php if ($error): ?><section role="alert"><?= $esc($error) ?></section><?php endif ?>
<?php if ($secret): ?><section>کلید جدید <?= $esc($_POST['client_id']) ?> را اکنون ذخیره کنید. فقط یک بار نمایش داده می‌شود.
<input readonly aria-label="کلید سرویس" id="service-secret" dir="ltr" value="<?= $esc($secret) ?>"></section>
<?php elseif (isset($_GET['saved'])): ?><section>درخواست ثبت شد.</section><?php endif ?>
<div class="cols">
<?php foreach (['کاربران مرورگر در ۵ دقیقهٔ اخیر'=>$online,'توکن‌های فعال سرویس‌ها'=>array_sum($counts),'رویداد موفق در ۲۴ ساعت'=>$stats['successes'],
    'ورود یا تبادل ناموفق'=>$stats['failures'],'خروج سراسری در ۲۴ ساعت'=>$stats['logouts']] as $label=>$value): ?>
<article><?= $label ?><strong><?= (int)$value ?></strong></article>
<?php endforeach ?>
</div>
<section><h2>موفقیت ورود و تبادل کد · <?= $period ?> روز</h2>
<div class="line"><a href="?days=1">امروز</a><a href="?days=7">هفته</a><a href="?days=30">ماه</a></div>
<?php if (!$days): ?>هنوز رویدادی ثبت نشده است.<?php endif ?>
<?php foreach ($days as $day): ?>
<div class="line"><bdi><?= $esc($day['day']) ?></bdi><progress value="<?= (int)$day['successes'] ?>" max="<?= (int)$day['total'] ?>"></progress>
<?= (int)$day['successes'] ?> از <?= (int)$day['total'] ?></div>
<?php endforeach ?></section>
<section><details><summary>مرورگرها و سیستم‌عامل‌های فعال</summary>
<?php foreach ($devices as $device): ?>
<div class="line"><bdi><?= $esc(implode(' · ',[$device['device_type'],$device['os'],$device['browser']])) ?></bdi>
<?= (int)$device['total'] ?> نشست</div>
<?php endforeach ?></details></section>
<section><h2>سرویس‌های متصل</h2>
<a href="?new=1#service">افزودن سرویس</a>
<?php foreach ($clients as $id=>$client):
    if (empty($client['sso_callbacks'])) continue;
    $callback = $client['sso_callbacks'][0];
?>
<div class="line"><b><?= $esc($client['label'] ?? $id) ?></b>
<bdi><?= $esc($id) ?></bdi> <?= !in_array('sso.exchange',$client['permissions']) ? 'تعلیق' : 'فعال' ?>
<?php if (isset($services[$id])): ?>
<span><?= round(100*$services[$id]['successes']/$services[$id]['total'],1) ?>٪ موفق · آخرین تلاش <bdi><?= $esc($services[$id]['seen']) ?></bdi></span>
<?php endif ?>
<span><?= (int)($counts[$id] ?? 0) ?> توکن</span>
<span><?= empty($client['sso_pkce'])?'بدون PKCE':'PKCE' ?></span>
<span><?= ssoBrowserHandoffAllowed($client,$callback)?'فرم داخلی فعال':'فقط دریافت نشست' ?></span>
<a href="?trace=<?= urlencode($id) ?>#events">گزارش</a>
<?php if (!empty($client['managed'])): ?><a href="?edit=<?= urlencode($id) ?>#service">ویرایش</a><?php else: ?>تنظیمات فایل<?php endif ?>
</div>
<details><summary>بررسی اتصال و نمونهٔ PHP</summary>
<?php foreach ($client['sso_callbacks'] as $url): ?>
<p><bdi><?= $esc($url) ?></bdi> · <?= ssoClientId($url)===(string)$id?'معتبر':'غیرفعال یا تکراری' ?></p>
<?php endforeach ?>
<pre dir="ltr"><?= $esc("require 'VenuxIdentity.php';\n\$auth = new VenuxIdentity(".var_export((string)$id,true).", ".var_export($callback,true).", getenv('VENUX_SECRET'));\n\$auth->start();") ?></pre>
</details>
<?php endforeach ?></section>
<?php function confirmSsoAdmin(string $csrf): void { ?>
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<div class="cols">
<label>رمز مدیر<input type="password" required name="password" autocomplete="current-password"></label>
<label>کد دومرحله‌ای در صورت فعال بودن<input name="otp" autocomplete="one-time-code"></label>
</div>
<?php } ?>
<section id="service"><details <?= $row || isset($_GET['new'])?'open':'' ?>><summary><?= $row?'ویرایش سرویس':'ثبت سرویس جدید' ?></summary>
<form method="post" id="sso-form">
<input type="hidden" name="revision" value="<?= (int)($row['revision'] ?? 0) ?>">
<div class="cols">
<label>شناسه<input name="client_id" dir="ltr" required pattern="[a-z0-9_\-]{1,64}" <?= $row?'readonly':'' ?> value="<?= $row?$esc($edit):'' ?>"></label>
<label>نام سرویس<input name="label" required maxlength="100" value="<?= $esc($row['label'] ?? '') ?>"></label>
<label>اعتبار توکن به روز<input type="number" name="days" min="1" max="90" value="<?= (int)($row['lifetime_days'] ?? 7) ?>"></label>
</div>
<label>بازگشت HTTPS، هر نشانی در یک خط<textarea dir="ltr" name="callbacks" required><?= $esc(implode("\n",$row['sso_callbacks'] ?? [])) ?></textarea></label>
<label>وب‌هوک اختیاری روی دامنهٔ بازگشت<input dir="ltr" name="webhook" type="url" value="<?= $esc($row['webhook'] ?? '') ?>"></label>
<div class="line">
<label><input name="enabled" type="checkbox" <?= ($row['enabled'] ?? true)?'checked':'' ?>> فعال</label>
<label><input name="email_login" type="checkbox" <?= !empty($row['email_login'])?'checked':'' ?>> ورود با ایمیل تأییدشده برای فرم داخلی</label>
<label><input name="require_mfa" type="checkbox" <?= !empty($row['require_mfa'])?'checked':'' ?>> فقط حساب‌های دارای ورود دومرحله‌ای</label>
<label><input name="handoff" type="checkbox" <?= !empty($row['handoff'])?'checked':'' ?>> فرم داخلی سایت مورد اعتماد</label>
<?php if ($row): ?><label><input name="rotate" type="checkbox"> تعویض فوری کلید</label><?php endif ?>
</div>
<div class="line">اطلاعات اضافی
<?php foreach (SSO_CLAIMS as $claim): ?>
<label><input type="checkbox" name="scopes[]" value="<?= $claim ?>" <?= in_array($claim,explode(',',$row['scopes'] ?? ''))?'checked':'' ?>> <?= $claim ?></label>
<?php endforeach ?></div>
<div class="line">رویدادهای وب‌هوک
<?php foreach (SSO_NOTIFICATIONS as $event): ?>
<label><input type="checkbox" name="notifications[]" value="<?= $event ?>" <?= in_array($event,explode(',',$row['notifications'] ?? 'session.revoked_all'))?'checked':'' ?>> <?= $event ?></label>
<?php endforeach ?></div>
<p>تعلیق سرویس یا فعال کردن الزام دومرحله‌ای توکن‌های آن را باطل می‌کند. تغییر تنظیمات کدهای در انتظار را باطل می‌کند.</p>
<?php confirmSsoAdmin($csrfToken) ?>
<button>ذخیرهٔ تنظیمات</button>
<?php if (!empty($row['webhook'])): ?><button name="test_hook" value="<?= $esc($edit) ?>">ارسال آزمایشی به مقصد ذخیره‌شده</button><?php endif ?>
</form></details></section>
<section>
<h2>آزمایش ورود بدون نمایش فرم Core</h2>
<p>آدرس بازگشت را با تنظیمات سرویس تطبیق دهید و ساخت چالش S256 و دسترسی مرورگر به کوکی را بررسی کنید.</p>
<form id="probe" class="cols">
<label>سرویس<select name="service">
<?php foreach ($clients as $id=>$item): if (empty($item['managed']) || !$item['enabled']) continue; ?>
<option value="<?= $esc($id) ?>"><?= $esc($item['label']) ?></option>
<?php endforeach ?></select></label>
<label>آدرس بازگشت<input type="url" required name="callback" dir="ltr"></label>
<button>بررسی آدرس و PKCE</button>
</form>
<p id="probe-result" role="status"></p>
<script type="application/json" id="registered-callbacks"><?= json_encode(array_map(static fn($item)=>$item['sso_callbacks'] ?? [],$clients),JSON_HEX_TAG) ?></script>
<script src="../assets/sso-check.js" defer></script>
</section>
<section>
<h2>نشست‌های سرویس‌ها</h2>
<form method="post" id="inspect" class="cols">
    <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
    <label>اثر انگشت SHA-256 توکن<input name="digest" dir="ltr" pattern="[a-f0-9]{64}" required></label>
    <button>بررسی وضعیت توکن</button>
</form>
<?php if (isset($inspected)): ?>
<p role="status"><?= $inspected ? $esc(implode(' · ',$inspected)) : 'توکن فعال پیدا نشد.' ?></p>
<?php endif ?>
<?php foreach ($pdo->query("SELECT a.client_id,t.user_id,t.created_at,t.last_used_at,t.expires_at,a.scopes
    FROM sso_access a JOIN user_tokens t ON t.id=a.token_id WHERE t.expires_at>NOW() ORDER BY t.id DESC LIMIT 50") as $item): ?>
<div class="line"><bdi><?= $esc($item['client_id']) ?></bdi>
کاربر <?= (int)$item['user_id'] ?> · آخرین استفاده <bdi><?= $esc($item['last_used_at'] ?? '—') ?></bdi>
انقضا <bdi><?= $esc($item['expires_at']) ?></bdi> <bdi><?= $esc($item['scopes']) ?></bdi></div>
<?php endforeach ?>
</section>
<section>
<h2>هشدارهای ده دقیقهٔ اخیر</h2>
<?php $risks = $pdo->query("SELECT client_id,outcome,COUNT(*) failures FROM sso_events
    WHERE created_at>NOW()-INTERVAL 10 MINUTE AND outcome IN ('failed','invalid_code','invalid_handoff','limited')
    GROUP BY client_id,outcome HAVING COUNT(*)>=5 ORDER BY failures DESC LIMIT 30")->fetchAll(); ?>
<?php if (!$risks): ?>هیچ موردی با پنج خطا یا بیشتر ثبت نشده است.<?php endif ?>
<?php foreach ($risks as $risk): ?>
<div class="line"><bdi><?= $esc($risk['client_id'] ?: 'Core') ?></bdi>
<?= (int)$risk['failures'] ?> خطا · <bdi><?= $esc($risk['outcome']) ?></bdi></div>
<?php endforeach ?>
</section>
<section id="events"><h2>ردیابی درخواست و رویدادهای امنیتی</h2>
<form class="cols"><input aria-label="شناسهٔ درخواست یا سرویس" name="trace" dir="ltr" placeholder="Request ID / Client ID" value="<?= $esc($trace) ?>"><button>جست‌وجو</button></form>
<?php foreach ($events as $entry): ?>
<div class="line"><?php foreach (['created_at','client_id','user_id','event','outcome','request_id'] as $field): ?>
<bdi><?= $esc($entry[$field]) ?></bdi><?php endforeach ?></div>
<?php endforeach ?></section>
<section><h2>تحویل وب‌هوک‌ها</h2>
<?php foreach ($pdo->query('SELECT * FROM sso_deliveries ORDER BY id DESC LIMIT 30') as $job): ?>
<div class="line"><bdi><?= $esc($job['client_id'].' · '.$job['event'].' · '.$job['created_at']) ?></bdi>
<?= $job['sent_at']?'تحویل شد':((int)$job['attempts']>=6?'متوقف':'در صف') ?> · <?= (int)$job['attempts'] ?> تلاش
<?php if (!$job['sent_at']): ?><details><summary>ارسال مجدد</summary><form method="post"><?php confirmSsoAdmin($csrfToken) ?>
<button name="retry" value="<?= (int)$job['id'] ?>">ثبت</button></form></details><?php endif ?>
</div><?php endforeach ?></section>
</div>
<?php require __DIR__.'/layout_footer.php'; ?>
