<?php
if (!defined('VENUX_CORE')) exit;

function saveFileSsoKey(PDO $pdo, string $id, #[\SensitiveParameter] mixed $input, int $admin): void
{
    $key = is_string($input) ? trim($input) : '';
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
        throw new DomainException('کلید سرویس باید ۶۴ کاراکتر از 0 تا 9 و a تا f باشد.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW())
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()')
            ->execute([fileSsoKeySetting($id), hash('sha256', $key)]);
        ssoEvent($pdo, $id, 'key.updated', 'admin-'.$admin);
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function saveFileSsoSmsLogin(PDO $pdo, string $id, bool $enabled, int $admin): void
{
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1 FOR UPDATE')->fetchColumn();
        $client = integrationClients()[$id] ?? [];
        if (!canManageFileSsoSms($client)) {
            throw new DomainException('فرم داخلی همراه با PKCE برای این سرویس فایلی فعال نیست.');
        }
        if ($enabled) {
            $pdo->prepare('INSERT INTO sso_sms_clients (client_id) VALUES (?) ON DUPLICATE KEY UPDATE client_id=client_id')
                ->execute([$id]);
        } else {
            $pdo->prepare('DELETE FROM sso_sms_clients WHERE client_id=?')->execute([$id]);
        }
        ssoEvent($pdo, $id, $enabled ? 'sms.enabled' : 'sms.disabled', 'admin-'.$admin);
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function saveSsoService(PDO $pdo, array $input, int $admin): ?string
{
    foreach (['client_id','label','callbacks','webhook','revision','days'] as $field) {
        if (!is_string($input[$field] ?? null)) throw new DomainException('فرم ناقص است.');
    }
    if (isset($input['sms_login']) && !isset($input['handoff'])) {
        throw new DomainException('برای ورود پیامکی، فرم داخلی سرویس را هم فعال کنید.');
    }
    $id = trim($input['client_id']);
    $label = trim($input['label']);
    $urls = array_unique(preg_split('/\s+/', trim($input['callbacks'])));
    $webhook = trim($input['webhook']);
    $days = filter_var($input['days'], FILTER_VALIDATE_INT);
    $revision = (int)$input['revision'];
    $notifications = array_intersect(SSO_NOTIFICATIONS,$input['notifications'] ?? []);
    $scopes = array_intersect(SSO_CLAIMS, $input['scopes'] ?? []);
    if ($id === '0' || !preg_match('/^[a-z0-9_-]{1,64}$/D', $id) || $label === '' || mb_strlen($label)>100
        || $days<1 || $days>90 || count($urls)>10) {
        throw new DomainException('شناسه، نام، مدت اعتبار یا تعداد آدرس‌ها را بررسی کنید.');
    }
    foreach ($urls as $url) {
        if (!isHttpsCallback($url) || strlen($url)>1024 || str_contains($url,'?') || str_contains($url,'*')) {
            throw new DomainException('نشانی بازگشت باید دقیق، بدون پارامتر و با HTTPS باشد.');
        }
    }
    if ($webhook !== '') {
        $parts = parse_url($webhook);
        if (!isHttpsCallback($webhook) || strlen($webhook)>1024 || isset($parts['port']) || isset($parts['query'])
            || !filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !in_array('https://'.$parts['host'],array_map('ssoCallbackOrigin',$urls),true)) {
            throw new DomainException('وب‌هوک باید روی همان دامنهٔ بازگشت و پورت استاندارد HTTPS باشد.');
        }
    }
    $pdo->beginTransaction();
    try {
        $pdo->query("SELECT id FROM admins ORDER BY id LIMIT 1 FOR UPDATE")->fetchColumn();
        $path = __DIR__.'/../config/integrations.local.php';
        $clients = ssoServices($pdo, withVenuxBrowserClients(is_file($path) ? require $path : []));
        $current = $clients[$id] ?? null;
        if (($current && empty($current['managed'])) || ($current['revision'] ?? 0) != $revision) {
            throw new DomainException('شناسه تکراری است یا تنظیمات تغییر کرده است. صفحه را تازه کنید.');
        }
        foreach ($clients as $key=>$client) {
            if ((string)$key !== $id && array_intersect($urls, $client['sso_callbacks'] ?? [])) {
                throw new DomainException('نشانی بازگشت قبلاً برای سرویس دیگری ثبت شده است.');
            }
        }
        $secret = !$current || isset($input['rotate']) ? bin2hex(random_bytes(32)) : null;
        $digest = $secret ? hash('sha256',$secret) : $current['key_hash'];
        $values = [$label,json_encode(array_values($urls),JSON_THROW_ON_ERROR),$digest,
            (int)isset($input['enabled']),(int)isset($input['handoff']),implode(',',$scopes),$days,$webhook,(int)isset($input['require_mfa']),implode(',',$notifications),(int)isset($input['email_login']),$id];
        if ($current) {
            $pdo->prepare('UPDATE sso_services SET label=?,callbacks=?,key_hash=?,enabled=?,handoff=?,
                scopes=?,lifetime_days=?,webhook=?,require_mfa=?,notifications=?,email_login=?,revision=revision+1 WHERE client_id=?')->execute($values);
            $pdo->prepare('DELETE FROM sso_email_login WHERE client_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM sso_codes WHERE client_id=?')->execute([$id]);
            if (!isset($input['enabled']) || (isset($input['require_mfa']) && !$current['require_mfa'])) {
                $pdo->prepare('DELETE t FROM user_tokens t JOIN sso_access a ON a.token_id=t.id WHERE a.client_id=?')->execute([$id]);
            }
        } else {
            $pdo->prepare('INSERT INTO sso_services(label,callbacks,key_hash,enabled,handoff,scopes,lifetime_days,webhook,require_mfa,notifications,email_login,client_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($values);
        }
        // Invalidate pending SMS proofs on every policy or credential change.
        $pdo->prepare('DELETE FROM sso_sms_clients WHERE client_id=?')->execute([$id]);
        if (isset($input['sms_login'])) {
            $pdo->prepare('INSERT INTO sso_sms_clients(client_id) VALUES (?)')->execute([$id]);
        }
        ssoEvent($pdo,$id, $secret ? 'key.issued' : 'service.updated', 'admin-'.$admin);
        $pdo->commit();
        return $secret;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
