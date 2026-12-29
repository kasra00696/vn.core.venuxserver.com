<?php
if (!defined('VENUX_CORE')) exit;
require_once __DIR__.'/../includes/sso_reports.php';
$filterClient = $param('client');
$query = $param('q');
$trace = $param('trace');
if ($trace !== '') {
    if (isset($clients[$trace])) $filterClient = $trace;
    else $query = $trace;
}
$status = $param('status');
$cursor = max(0,(int)$param('cursor'));
[$rows,$hasPrevious,$hasNext] = ssoReportPage($pdo,$tab,$filterClient,$query,$status,$cursor,$param('direction')==='back');
$filters = ['tab'=>$tab,'client'=>$filterClient,'q'=>$query,'status'=>$status];
$searchLabel = match ($tab) {
    'sessions'=>'شناسه یا نام کاربری',
    'events'=>'شناسهٔ کاربر یا درخواست',
    'hooks'=>'شمارهٔ ارسال یا UUID کاربر',
};
$columns = match ($tab) {
    'sessions'=>['کاربر','سرویس','آخرین استفاده','انقضا','دسترسی اضافی'],
    'events'=>['زمان','سرویس','کاربر','رویداد','نتیجه','شناسهٔ درخواست'],
    'hooks'=>['شماره','سرویس','رویداد','زمان','تلاش','وضعیت'],
};
?>
<section id="<?= $tab ?>">
<div class="toolbar"><h2><?= $tabs[$tab] ?></h2>
<?php if ($tab==='sessions'): ?><a href="?tab=tools#inspect">بررسی توکن ←</a><?php endif ?></div>
<form class="filters" method="get">
    <input type="hidden" name="tab" value="<?= $tab ?>">
    <label><?= $searchLabel ?><input name="q" dir="ltr" maxlength="64" value="<?= $esc($query) ?>"></label>
    <label>سرویس<select name="client"><option value="">همهٔ سرویس‌ها</option>
    <?php foreach ($clients as $id=>$item): ?>
        <option value="<?= $esc($id) ?>" <?= $filterClient===(string)$id?'selected':'' ?>><?= $esc($item['label'] ?? $id) ?></option>
    <?php endforeach ?></select></label>
    <?php if ($tab!=='sessions'): ?>
    <label>وضعیت<select name="status"><option value="">همه</option>
        <option value="ok" <?= $status==='ok'?'selected':'' ?>>موفق</option>
        <option value="failed" <?= $status==='failed'?'selected':'' ?>>ناموفق</option>
        <?php if ($tab==='hooks'): ?><option value="pending" <?= $status==='pending'?'selected':'' ?>>در صف</option><?php endif ?>
    </select></label>
    <?php endif ?>
    <button>جست‌وجو</button><a href="?tab=<?= $tab ?>">پاک کردن</a>
</form>
<?php if (!$rows): ?><p class="empty">رکوردی برای نمایش پیدا نشد.</p>
<?php else: ?>
<div class="sheet"><table>
<thead><tr><?php foreach ($columns as $heading): ?><th><?= $heading ?></th><?php endforeach ?></tr></thead>
<tbody>
<?php foreach ($rows as $record):
    $service = $record['client_id'] ?: 'Core';
    $values = match ($tab) {
        'sessions'=>[$record['username'].' · '.$record['user_id'],$service,$record['last_used_at'] ?? 'استفاده نشده',
            $record['expires_at'],$record['scopes'] ?: '—'],
        'events'=>[$record['created_at'],$service,$record['user_id'] ?? '—',$record['event'],$record['outcome'],$record['request_id']],
        'hooks'=>[$record['id'],$service,$record['event'],$record['created_at'],$record['attempts'],
            $record['sent_at']?'تحویل شد':($record['attempts']>=6?'متوقف':'در صف')],
    };
?>
<tr data-record="<?= (int)$record['id'] ?>">
<?php foreach ($values as $index=>$value): ?>
<td data-label="<?= $columns[$index] ?>">
<?php if ($tab==='events' && $index===5): ?>
<a href="?tab=events&amp;q=<?= urlencode($value) ?>"><bdi><?= $esc($value) ?></bdi></a>
<?php elseif ($tab==='events' && $record['event']==='sms.log' && $index===4): ?>
<a href="sms.php?sms_log=<?= (int)$value ?>">رکورد پیامک #<?= (int)$value ?></a>
<?php elseif ($tab==='events' && $index===4):
    $outcomes = ['ok'=>'موفق','failed'=>'ناموفق','limited'=>'محدود شده','invalid_code'=>'کد نامعتبر',
        'invalid_handoff'=>'انتقال نامعتبر','login_required'=>'نیاز به ورود','OTP_REQUIRED'=>'نیاز به کد دومرحله‌ای',
        'disabled'=>'ورود پیامکی غیرفعال است','account_unavailable'=>'حساب فعال برای شماره پیدا نشد',
        'contact_unverified'=>'راه تماس برای بازیابی تأیید نشده است','delivery_failed'=>'خطا در ارسال کد',
        'accepted'=>'پذیرفته‌شده برای ارسال','service_unauthorized'=>'اعتبارنامهٔ سرویس پذیرفته نشد',
        'gateway_unavailable'=>'درگاه پیامک آماده نیست','invalid_phone'=>'شماره موبایل نامعتبر است',
        'service_limited'=>'سقف درخواست سرویس','ip_limited'=>'سقف درخواست نشانی شبکه',
        'account_limited'=>'سقف درخواست شماره یا حساب','resend_limited'=>'درخواست مجدد زودهنگام'];
    $tone = $value==='ok'?'good':(in_array($value,['failed','limited','invalid_code','invalid_handoff'],true)?'bad':'');
?>
<span class="state <?= $tone ?>" title="<?= $esc($value) ?>"><?= $esc($outcomes[$value] ?? $value) ?></span>
<?php else: ?><bdi><?= $esc($value) ?></bdi><?php endif ?>
<?php if ($tab==='hooks' && $index===5 && !$record['sent_at']): ?>
<details><summary>ارسال مجدد</summary><form method="post"><?php confirmSsoAdmin($csrfToken) ?>
<button name="retry" value="<?= (int)$record['id'] ?>">تأیید ارسال</button></form></details>
<?php endif ?>
</td>
<?php endforeach ?>
</tr>
<?php endforeach ?>
</tbody></table></div>
<div class="toolbar pager">
<?php if ($hasPrevious): ?>
<a rel="prev" href="?<?= $esc(http_build_query($filters+['direction'=>'back','cursor'=>$rows[0]['id']])) ?>">→ جدیدتر</a>
<?php endif ?>
<span><?= count($rows) ?> مورد در این صفحه</span>
<?php if ($hasNext): ?>
<a rel="next" href="?<?= $esc(http_build_query($filters+['cursor'=>$rows[array_key_last($rows)]['id']])) ?>">قدیمی‌تر ←</a>
<?php endif ?>
</div>
<?php endif ?>
</section>
