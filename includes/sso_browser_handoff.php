<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__ . '/sso.php';

const CORE_SSO_BINDING_COOKIE = '__Host-venux_sso_binding';

function ssoCallbackOrigin(string $redirect): string
{
    $parts = parse_url($redirect);
    $port = $parts['port'] ?? 443;
    return 'https://' . strtolower($parts['host']) . ($port === 443 ? '' : ':' . $port);
}

function ssoBrowserBinding(bool $refresh = false): ?string
{
    $cookie = $_COOKIE[CORE_SSO_BINDING_COOKIE] ?? '';
    if (!is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/D', $cookie)) {
        if (!$refresh) {
            return null;
        }
        $cookie = bin2hex(random_bytes(32));
    }

    if ($refresh) {
        setcookie(CORE_SSO_BINDING_COOKIE, $cookie, [
            'expires' => time() + 900,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'None',
        ]);
    }
    return hash('sha256', $cookie);
}

function ssoHandoffHash(string $code, string $binding, string $state): string
{
    return hash('sha256', "browser-handoff:$code:$binding:$state");
}

function ssoBrowserHandoffAllowed(array $client, string $redirect): bool
{
    return in_array('sso.browser_session', $client['permissions'] ?? [], true)
        && integrationCallbackAllowed($client, 'sso_callbacks', $redirect)
        && (!array_key_exists('sso_browser_session_callbacks', $client)
            || integrationCallbackAllowed($client, 'sso_browser_session_callbacks', $redirect));
}

function ssoHandoffRequest(array $input): ?array
{
    if (!array_key_exists('browser_handoff', $input)) {
        return null;
    }
    $client = integrationClient('sso.browser_session');
    if ($client === null || ssoPkceClient($client['id']) === null) {
        apiError(401, 'اعتبارنامهٔ سرویس مجاز برای ایجاد نشست مرورگر لازم است.');
    }
    $handoff = $input['browser_handoff'];
    if (!is_array($handoff)) {
        apiError(400, 'درخواست ساخت نشست مرورگر نامعتبر است.');
    }
    $redirect = $handoff['redirect_uri'] ?? '';
    $binding = $handoff['browser_challenge'] ?? '';
    $state = $handoff['state'] ?? '';
    if (!is_string($redirect) || !ssoBrowserHandoffAllowed($client, $redirect)
        || ssoClientId($redirect) !== $client['id']
        || !is_string($binding) || !preg_match('/^[a-f0-9]{64}$/D', $binding)
        || !is_string($state) || !preg_match('/^[A-Za-z0-9._~-]{16,256}$/D', $state)) {
        apiError(400, 'درخواست ساخت نشست مرورگر نامعتبر است.');
    }
    return ['client' => $client['id'], 'redirect' => $redirect, 'binding' => $binding, 'state' => $state];
}

function attachSsoHandoff(PDO $pdo, array $result, ?array $handoff): array
{
    if ($handoff === null || !($result['success'] ?? false)) {
        return $result;
    }

    $userId = (int)$result['user']['id'];
    try {
        $pdo->beginTransaction();
        $account = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $account->execute([$userId]);
        if (!$account->fetchColumn()) {
            $pdo->rollBack();
            return $result + ['browser_handoff_error' => 'login_required'];
        }
        $token = $pdo->prepare('SELECT 1 FROM user_tokens
            WHERE user_id = ? AND token = ? AND expires_at > NOW() FOR UPDATE');
        $token->execute([$userId, coreTokenDigest($result['token_data']['token'])]);
        if (!$token->fetchColumn()) {
            $pdo->rollBack();
            return $result + ['browser_handoff_error' => 'login_required'];
        }
        $code = bin2hex(random_bytes(32));
        $hash = ssoHandoffHash($code, $handoff['binding'], $handoff['state']);
        storeSsoCode($pdo, $hash, $userId, $handoff['redirect'], $handoff['client']);
        ssoEvent($pdo,$handoff['client'],'handoff.issued','ok',$userId);
        $pdo->commit();
        return $result + ['browser_handoff' => ['code' => $code, 'expires_in' => 90]];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Unable to issue browser handoff');
        return $result + ['browser_handoff_error' => 'temporarily_unavailable'];
    }
}
