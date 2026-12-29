<?php
if (!defined('VENUX_CORE')) exit;

const SSO_NOTIFICATIONS = ['session.revoked_all','auth.login','user.created','user.updated','user.password_changed','auth.mfa_enabled','auth.mfa_disabled'];
const SSO_CLAIMS = ['email', 'phone', 'balance_irr'];

function ssoEvent(PDO $pdo, string $client, string $event, string $outcome, ?int $user = null): void
{
    $pdo->prepare('INSERT INTO sso_events(request_id,client_id,user_id,event,outcome) VALUES (?,?,?,?,?)')
        ->execute([coreRequestId(), $client, $user, $event, $outcome]);
}

function ssoSmsLogEvent(PDO $pdo, string $client, ?int $logId, int $userId): void
{
    if ($logId !== null) {
        try {
            ssoEvent($pdo, $client, 'sms.log', (string)$logId, $userId);
        } catch (Throwable $e) {
            coreIncident($pdo, 'sms.event', $e);
        }
    }
}

function queueSsoEvent(PDO $pdo, int $user, string $event, ?string $client = null): void
{
    $pdo->prepare("INSERT INTO sso_deliveries(client_id,subject,event,due_at)
        SELECT DISTINCT a.client_id,u.uuid,?,NOW() FROM user_tokens t
        JOIN users u ON u.id=t.user_id JOIN sso_access a ON a.token_id=t.id
        JOIN sso_services c ON c.client_id=a.client_id
        WHERE t.user_id=? AND c.enabled=1 AND c.webhook<>'' AND t.expires_at>NOW()
        AND FIND_IN_SET(?,c.notifications) AND (? IS NULL OR a.client_id=?)")
        ->execute([$event,$user,$event,$client,$client]);
}

function canManageFileSsoSms(array $client): bool
{
    $callbacks = $client['sso_callbacks'] ?? [];
    return empty($client['managed']) && ($client['sso_pkce'] ?? false) === true
        && in_array('sso.exchange', $client['permissions'] ?? [], true)
        && in_array('sso.browser_session', $client['permissions'] ?? [], true)
        && !empty(array_intersect($callbacks, $client['sso_browser_session_callbacks'] ?? $callbacks));
}

function ssoServices(PDO $pdo, array $clients): array
{
    $smsClients = array_fill_keys($pdo->query('SELECT client_id FROM sso_sms_clients')->fetchAll(PDO::FETCH_COLUMN), true);
    foreach ($pdo->query('SELECT * FROM sso_services') as $row) {
        $id = $row['client_id'];
        if (isset($clients[$id])) {
            // A file-based service may also carry financial permissions. Keep its credentials authoritative.
            error_log('Duplicate SSO client ID: '.$id);
            unset($clients[$id]['sso_callbacks'], $clients[$id]['sso_browser_session_callbacks']);
            $clients[$id]['permissions'] = array_diff($clients[$id]['permissions'] ?? [],['sso.exchange','sso.browser_session']);
            continue;
        }
        $permissions = $row['enabled'] ? ['sso.exchange'] : [];
        if ($row['enabled'] && $row['handoff']) {
            $permissions[] = 'sso.browser_session';
        }
        $clients[$id] = $row + [
            'permissions' => $permissions,
            'sso_callbacks' => json_decode($row['callbacks'], true, 16, JSON_THROW_ON_ERROR),
            'sso_pkce' => true,
            'managed' => true,
        ];
    }
    foreach ($clients as $id => &$client) {
        $client['sms_login'] = isset($smsClients[$id]) && (!empty($client['managed']) || canManageFileSsoSms($client));
    }
    unset($client);
    return $clients;
}

function ssoClaims(array $user, ?array $client, ?string $granted = null): array
{
    if (empty($client['managed'])) {
        return $user;
    }
    $allowed = explode(',', $client['scopes']);
    if ($granted !== null) {
        $allowed = array_intersect($allowed, explode(',', $granted));
    }
    return array_intersect_key($user, array_flip(['id','uuid','username','display_name','is_verified', ...$allowed]));
}

function ssoAccess(PDO $pdo, int $tokenId): ?array
{
    $lookup = $pdo->prepare('SELECT client_id, scopes FROM sso_access WHERE token_id=?');
    $lookup->execute([$tokenId]);
    return $lookup->fetch() ?: null;
}

function sendSsoDeliveries(PDO $pdo): void
{
    require_once __DIR__.'/external_transport.php';
    $jobs = $pdo->query("SELECT d.*,c.webhook,c.key_hash FROM sso_deliveries d
        JOIN sso_services c ON c.client_id=d.client_id
        WHERE sent_at IS NULL AND due_at<=NOW() AND attempts<6 AND c.enabled=1 AND c.webhook<>''
        ORDER BY due_at LIMIT 5")->fetchAll();
    foreach ($jobs as $job) {
        $pdo->prepare('UPDATE sso_deliveries SET attempts=attempts+1,due_at=NOW()+INTERVAL 10 MINUTE WHERE id=?')
            ->execute([$job['id']]);
        $host = parse_url($job['webhook'], PHP_URL_HOST);
        $ip = gethostbyname($host);
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            continue;
        }
        $payload = json_encode(array_intersect_key($job, array_flip(['id','client_id','subject','event','created_at'])), JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "$timestamp.$payload", hash('sha256','webhook:'.$job['key_hash'],true));
        [$response,,$status] = CoreExternalTransport::http($job['webhook'], [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_POSTFIELDS => $payload, CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => ["$host:443:$ip"],
            CURLOPT_WRITEFUNCTION => static fn($handle,$data) => strlen($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json',"X-Venux-Time: $timestamp","X-Venux-Signature: $signature"],
        ]);
        if ($response !== false && $status >= 200 && $status < 300) {
            $pdo->prepare('UPDATE sso_deliveries SET sent_at=NOW() WHERE id=?')->execute([$job['id']]);
        }
    }
}
