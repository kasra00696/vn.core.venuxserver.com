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
        'setup' => 'SSO_SITE_SETUP_FA.md',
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

function canPrepareFileSsoKey(array $client): bool
{
    return empty($client['managed']) && !empty($client['sso_callbacks'])
        && (!empty($client['key_hash']) || in_array('sso.browser_session', $client['permissions'] ?? [], true));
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
    } elseif (isset($_POST['save_file_sms'])) {
        $id = $_POST['client_id'] ?? null;
        $enabled = $_POST['sms_enabled'] ?? null;
        if (!is_string($id) || !in_array($enabled, ['0', '1'], true)) {
            throw new DomainException('تنظیم ورود پیامکی نامعتبر است.');
        }
        saveFileSsoSmsLogin($pdo, $id, $enabled === '1', $adminId);
        header('Location: sso.php?tab=clients&saved=1', true, 303);
        exit;
    } elseif (isset($_POST['prepare_file_key']) || isset($_POST['save_file_key'])) {
        $id = $_POST['client_id'] ?? null;
        $client = is_string($id) ? (integrationClients()[$id] ?? []) : [];
        if (!canPrepareFileSsoKey($client)) {
            throw new DomainException('سرویس ورود یکپارچه با تنظیمات فایل پیدا نشد.');
        }
        if (isset($_POST['save_file_key'])) {
            saveFileSsoKey($pdo, $id, $_POST['file_sso_key'] ?? null, $adminId);
            header('Location: sso.php?tab=clients&key_saved=1', true, 303);
            exit;
        }
        $secret = bin2hex(random_bytes(32));
    } else {
        $secret = saveSsoService($pdo,$_POST,$adminId);
    }
    if (!$secret) {
        header('Location: sso.php?saved=1',true,303);
        exit;
    }
}
$tabs = ['overview'=>'نمای کلی','clients'=>'سرویس‌ها','sessions'=>'نشست‌ها','events'=>'رویدادها','hooks'=>'وب‌هوک‌ها','tools'=>'ابزارها و مستندات'];
$param = static fn(string $key) => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$tab = $param('tab');
if (!isset($tabs[$tab])) $tab = 'overview';
if (isset($_GET['new']) || isset($_GET['edit']) || isset($_POST['client_id'])) $tab = 'clients';
if (isset($_POST['digest'])) $tab = 'tools';
if (isset($_GET['trace'])) $tab = 'events';
$clients = array_filter(integrationClients(),static fn($item)=>!empty($item['sso_callbacks']));
$edit = $param('edit');
$row = !empty($clients[$edit]['managed']) ? $clients[$edit] : [];
$period = (int)$param('days');
if (!in_array($period,[1,7,30],true)) $period = 7;
$offset = $period - 1;
$showServices = $tab==='overview' || ($tab==='clients' && !$row && !isset($_GET['new']));
if ($showServices) {
    $counts = $pdo->query("SELECT a.client_id,COUNT(*) total FROM sso_access a JOIN user_tokens t ON t.id=a.token_id
        WHERE t.expires_at>NOW() GROUP BY a.client_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    $summary = $pdo->query("SELECT DATE(created_at) day,client_id,COUNT(*) total,SUM(outcome='ok') successes,
        SUM(outcome IN ('failed','invalid_code','limited')) failures,MAX(created_at) seen FROM sso_events
        WHERE created_at>=CURDATE()-INTERVAL $offset DAY AND event IN ('exchange','login')
        GROUP BY DATE(created_at),client_id");
    $days = $services = [];
    $total = $success = $failures = 0;
    foreach ($summary as $point) {
        $day = $point['day'];
        $key = $point['client_id'];
        $days[$day] ??= ['total'=>0,'successes'=>0];
        $services[$key] ??= ['total'=>0,'successes'=>0,'seen'=>''];
        foreach (['total','successes'] as $metric) {
            $days[$day][$metric] += $point[$metric];
            $services[$key][$metric] += $point[$metric];
        }
        $services[$key]['seen'] = max($services[$key]['seen'],$point['seen']);
        $total += $point['total'];
        $success += $point['successes'];
        $failures += $point['failures'];
    }
}
if ($tab === 'overview') {
    $today = new DateTimeImmutable($pdo->query('SELECT CURDATE()')->fetchColumn());
    $online = $pdo->query("SELECT COUNT(DISTINCT user_id) FROM user_browser_sessions
        WHERE expires_at>NOW() AND last_used_at>NOW()-INTERVAL 5 MINUTE")->fetchColumn();
    $devices = $pdo->query("SELECT os,browser,device_type,COUNT(*) total FROM user_browser_sessions
        WHERE expires_at>NOW() GROUP BY os,browser,device_type ORDER BY total DESC LIMIT 12");
    $logouts = $pdo->query("SELECT COUNT(*) FROM sso_events WHERE event='logout'
        AND created_at>=CURDATE()-INTERVAL $offset DAY")->fetchColumn();
    $peak = max([1,...array_column($days,'total')]);
}
require __DIR__.'/layout_header.php';
?>
<link rel="stylesheet" href="../assets/css/sso.css">
<div class="sso">
<header class="toolbar">
<h1>ورود یکپارچه</h1>
<a class="primary" href="?new=1#service">＋ افزودن سرویس</a>
</header>
<nav aria-label="مدیریت ورود یکپارچه">
<?php foreach ($tabs as $slug=>$label): ?>
<a href="?tab=<?= $slug ?>" <?= $slug===$tab?'aria-current="page"':'' ?>><?= $label ?></a>
<?php endforeach ?>
</nav>
<?php if ($error): ?><section role="alert"><?= $esc($error) ?></section><?php endif ?>
<?php if ($secret): ?><section>کلید جدید <?= $esc($_POST['client_id']) ?> را اکنون ذخیره کنید. فقط یک بار نمایش داده می‌شود.
<input readonly aria-label="کلید سرویس" id="service-secret" dir="ltr" value="<?= $esc($secret) ?>">
<?php if (isset($_POST['prepare_file_key'])): ?>
<p>برای فعال‌سازی، همین کلید را در «ثبت کلید ورود» این سرویس در Core و سپس در تنظیمات ورود یکپارچهٔ سایت مشتری ثبت کنید.</p>
<label>هش کلید جدید<input readonly dir="ltr" value="<?= $esc(hash('sha256', $secret)) ?>"></label>
<?php endif ?>
</section>
<?php elseif (isset($_GET['key_saved'])): ?><section role="status">کلید ورود سرویس ثبت شد. همین کلید را در پنل سایت مشتری بررسی و ذخیره کنید.</section>
<?php elseif (isset($_GET['saved'])): ?><section>درخواست ثبت شد.</section><?php endif ?>
<?php if ($tab==='overview'): ?>
<div class="toolbar"><h2>فعالیت حساب‌ها</h2><div class="range">
<?php foreach ([1=>'امروز',7=>'۷ روز',30=>'۳۰ روز'] as $length=>$name): ?>
<a href="?days=<?= $length ?>" <?= $length===$period?'aria-current="true"':'' ?>><?= $name ?></a>
<?php endforeach ?></div></div>
<section class="metrics">
<?php foreach (['آنلاین در ۵ دقیقهٔ اخیر'=>$online,'توکن فعال'=>array_sum($counts),'ورود و تبادل موفق'=>$success,
    'تلاش ناموفق'=>$failures,'خروج سراسری'=>$logouts] as $label=>$value): ?>
<div><span><?= $label ?></span><strong><?= number_format($value) ?></strong></div>
<?php endforeach ?>
</section>
<div class="overview-grid">
<section>
<div class="toolbar"><h2>روند ورود و تبادل کد</h2><b><?= $total ? round(100*$success/$total,1).'٪ موفق' : 'بدون داده' ?></b></div>
<div class="legend"><span>موفق</span><span>سایر درخواست‌ها</span></div>
<?php if ($total): ?>
<div class="plot" dir="ltr">
<?php for ($i=$offset; $i>=0; $i--):
    $date = $today->modify("-$i days")->format('Y-m-d');
    $point = $days[$date] ?? ['total'=>0,'successes'=>0];
    $caption = $date.' · '.$point['successes'].' / '.$point['total'];
?>
<div class="column" title="<?= $esc($caption) ?>" aria-label="<?= $esc($caption) ?>">
<div class="bar" style="height:<?= 100*$point['total']/$peak ?>%"><i style="height:<?= 100*$point['successes']/max(1,$point['total']) ?>%"></i></div>
<?php if ($period<=7 || $i%6===0 || $i===$offset): ?><small><?= substr($date,5) ?></small><?php endif ?>
</div>
<?php endfor ?>
</div>
<?php else: ?><p class="empty">در این بازه درخواستی ثبت نشده است.</p><?php endif ?>
</section>
<section><div class="toolbar"><h2>نشست‌های دستگاه‌ها</h2><a href="?tab=sessions">نشست‌ها ←</a></div>
<?php $deviceRows = $devices->fetchAll(); ?>
<?php if (!$deviceRows): ?><p class="empty">نشست مرورگر فعالی وجود ندارد.</p><?php endif ?>
<?php foreach ($deviceRows as $device): ?>
<div class="line"><bdi><?= $esc($device['browser'].' · '.$device['os']) ?></bdi>
<span><?= $esc($device['device_type']) ?></span><b><?= number_format($device['total']) ?></b></div>
<?php endforeach ?></section>
</div>
<?php endif ?>
<?php if ($showServices): ?>
<section><div class="toolbar"><h2>سرویس‌های متصل</h2><span><?= count($clients) ?> سرویس · <?= $period ?> روز اخیر</span></div>
<?php foreach ($clients as $id=>$client):
    if (empty($client['sso_callbacks'])) continue;
    $callback = $client['sso_callbacks'][0];
?>
<?php $enabled = in_array('sso.exchange',$client['permissions'] ?? [],true); ?>
<div class="service-row">
<div><b><?= $esc($client['label'] ?? $id) ?></b>
<small dir="ltr"><?= $esc(parse_url($callback,PHP_URL_HOST)) ?></small></div>
<span class="state <?= $enabled?'good':'bad' ?>"><?= $enabled?'فعال':'تعلیق' ?></span>
<div><?= number_format($counts[$id] ?? 0) ?> توکن فعال
<small><?= isset($services[$id]) ? round(100*$services[$id]['successes']/$services[$id]['total'],1).'٪ موفق' : 'بدون تلاش ورود' ?></small></div>
<div><?= ssoBrowserHandoffAllowed($client,$callback)?'فرم داخلی':'فقط دریافت نشست' ?>
<small><?= empty($client['sso_pkce'])?'بدون PKCE':'PKCE' ?><?= empty($client['sms_login'])?'':' · پیامک' ?><?= empty($client['email_login'])?'':' · ایمیل' ?></small></div>
<div class="actions">
<a href="?tab=events&client=<?= urlencode($id) ?>">گزارش</a>
<?php if (!empty($client['managed'])): ?><a href="?edit=<?= urlencode($id) ?>#service">ویرایش</a><?php else: ?>تنظیمات فایل<?php endif ?>
</div></div>
<details><summary>اطلاعات اتصال و نمونهٔ PHP</summary>
<p>شناسهٔ سرویس <bdi><?= $esc($id) ?></bdi> · آخرین تلاش <bdi><?= $esc($services[$id]['seen'] ?? '—') ?></bdi></p>
<?php foreach ($client['sso_callbacks'] as $url): ?>
<p><bdi><?= $esc($url) ?></bdi> · <?= ssoClientId($url)===(string)$id?'معتبر':'غیرفعال یا تکراری' ?></p>
<?php endforeach ?>
<pre dir="ltr"><?= $esc("require 'VenuxIdentity.php';\n\$auth = new VenuxIdentity(".var_export((string)$id,true).", ".var_export($callback,true).", getenv('VENUX_SECRET'));\n\$auth->start();") ?></pre>
</details>
<?php if (canManageFileSsoSms($client)): ?>
<details><summary>ورود پیامکی با کاوه‌نگار (<?= $client['sms_login'] ? 'فعال' : 'غیرفعال' ?>)</summary>
<form method="post">
<input type="hidden" name="client_id" value="<?= $esc($id) ?>">
<input type="hidden" name="sms_enabled" value="<?= $client['sms_login'] ? '0' : '1' ?>">
<?php confirmSsoAdmin($csrfToken) ?>
<button type="submit" name="save_file_sms" value="1"><?= $client['sms_login'] ? 'غیرفعال کردن ورود پیامکی' : 'فعال کردن ورود پیامکی' ?></button>
</form>
</details>
<?php endif ?>
<?php if (canPrepareFileSsoKey($client)): ?>
<details><summary>ثبت کلید ورود</summary>
<form method="post">
<input type="hidden" name="client_id" value="<?= $esc($id) ?>">
<p>خود کلید سرویس را وارد کنید. Core هش آن را ذخیره می‌کند و کلید ورود قبلی را جایگزین می‌کند.</p>
<label>کلید ورود سرویس<input type="password" name="file_sso_key" dir="ltr" autocomplete="new-password" required pattern="[0-9a-f]{64}" maxlength="64"></label>
<?php confirmSsoAdmin($csrfToken) ?>
<button type="submit" name="save_file_key" value="1">ذخیرهٔ کلید ورود</button>
</form>
</details>
<details><summary>آماده‌سازی کلید جدید</summary>
<form method="post">
<input type="hidden" name="client_id" value="<?= $esc($id) ?>">
<p>کلید پس از تأیید مدیر نمایش داده می‌شود. سپس همان کلید را در پنل هر دو سایت ثبت کنید.</p>
<?php confirmSsoAdmin($csrfToken) ?>
<button type="submit" name="prepare_file_key" value="1">تولید و نمایش کلید</button>
</form>
</details>
<?php endif ?>
<?php endforeach ?></section>
<?php endif ?>
<?php function confirmSsoAdmin(string $csrf): void { ?>
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
<div class="cols">
<label>رمز مدیر<input type="password" required name="password" autocomplete="current-password"></label>
<label>کد دومرحله‌ای در صورت فعال بودن<input name="otp" autocomplete="one-time-code"></label>
</div>
<?php } ?>
<?php if ($tab==='clients' && ($row || isset($_GET['new']))): ?>
<section id="service"><h2><?= $row?'ویرایش سرویس':'ثبت سرویس جدید' ?></h2>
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
<label><input name="handoff" type="checkbox" <?= !empty($row['handoff'])?'checked':'' ?>> فرم داخلی سایت مورد اعتماد</label>
<label><input name="sms_login" type="checkbox" <?= !empty($row['sms_login'])?'checked':'' ?>> ورود پیامکی با کاوه‌نگار</label>
<label><input name="email_login" type="checkbox" <?= !empty($row['email_login'])?'checked':'' ?>> ورود با ایمیل تأییدشده برای فرم داخلی</label>
<label><input name="require_mfa" type="checkbox" <?= !empty($row['require_mfa'])?'checked':'' ?>> فقط حساب‌های دارای ورود دومرحله‌ای</label>
<?php if ($row): ?><label><input name="rotate" type="checkbox"> تعویض فوری کلید</label><?php endif ?>
</div>
<div class="line"><b>اطلاعات اضافی</b>
<?php foreach (SSO_CLAIMS as $claim): ?>
<label><input type="checkbox" name="scopes[]" value="<?= $claim ?>" <?= in_array($claim,explode(',',$row['scopes'] ?? ''))?'checked':'' ?>> <?= $claim ?></label>
<?php endforeach ?></div>
<div class="line"><b>رویدادهای وب‌هوک</b>
<?php foreach (SSO_NOTIFICATIONS as $event): ?>
<label><input type="checkbox" name="notifications[]" value="<?= $event ?>" <?= in_array($event,explode(',',$row['notifications'] ?? 'session.revoked_all'))?'checked':'' ?>> <?= $event ?></label>
<?php endforeach ?></div>
<p>تعلیق سرویس یا فعال کردن الزام دومرحله‌ای توکن‌های آن را باطل می‌کند. تغییر تنظیمات کدهای در انتظار را باطل می‌کند.</p>
<?php confirmSsoAdmin($csrfToken) ?>
<button>ذخیرهٔ تنظیمات</button>
<?php if (!empty($row['webhook'])): ?><button name="test_hook" value="<?= $esc($edit) ?>">ارسال آزمایشی به مقصد ذخیره‌شده</button><?php endif ?>
</form></section>
<?php endif ?>
<?php if ($tab==='tools'): ?>
<section><div class="toolbar"><h2>اتصال سایت با فرم اختصاصی</h2>
<a href="?download=setup">راهنمای راه‌اندازی سایت</a><a href="?download=guide">دانلود راهنمای API</a><a href="?download=php">نمونهٔ PHP</a></div></section>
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
</section>
<?php endif ?>
<?php if ($tab==='overview'): ?>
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
<?php endif ?>
<?php if (in_array($tab,['sessions','events','hooks'],true)) require __DIR__.'/sso_records.php'; ?>
</div>
<?php require __DIR__.'/layout_footer.php'; ?>
