<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__ . '/integrations.php';

function ssoClientId(string $redirect): ?string
{
    $matched = null;
    foreach (integrationClients() as $id => $client) {
        if (in_array('sso.exchange', $client['permissions'] ?? [], true)
            && integrationCallbackAllowed($client, 'sso_callbacks', $redirect)) {
            if ($matched !== null) {
                return null;
            }
            $matched = (string)$id;
        }
    }
    return $matched;
}

function ssoBrowserRequest(bool $handoff = false): array
{
    $redirect = $_POST['redirect_uri'] ?? $_GET['redirect_uri'] ?? $_GET['return_to'] ?? '';
    $state = $_POST['state'] ?? $_GET['state'] ?? '';
    $challenge = $_POST['code_challenge'] ?? $_GET['code_challenge'] ?? '';
    if ($redirect === '') {
        return ['', '', '', ''];
    }
    $client = is_string($redirect) ? ssoClientId($redirect) : null;
    if (!$client || !is_string($state) || !preg_match('/^[A-Za-z0-9._~-]{16,256}$/D', $state)) {
        http_response_code(400);
        exit('نشانی بازگشت یا شناسه نشست ورود یکپارچه نامعتبر است.');
    }
    if (!$handoff && !empty(integrationClients()[$client]['managed']) && $challenge === '') {
        http_response_code(400);
        exit('PKCE required');
    }
    if ($challenge !== '' && (!is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)
        || !ssoPkceClient($client))) {
        http_response_code(400);
        exit('درخواست ورود یکپارچه نامعتبر است.');
    }
    return [$redirect, $state, $client, $challenge];
}

function ssoBrowserQuery(string $redirect, string $state, string $challenge): string
{
    if ($redirect === '') {
        return '';
    }
    $params = ['redirect_uri' => $redirect, 'state' => $state];
    if ($challenge !== '') {
        $params['code_challenge'] = $challenge;
    }
    return '?' . http_build_query($params);
}

function ssoPkceClient(string $id): ?array
{
    $client = integrationClients()[$id] ?? [];
    if (($client['sso_pkce'] ?? false) !== true || !in_array('sso.exchange', $client['permissions'] ?? [], true)) {
        return null;
    }
    return ['id' => $id] + $client;
}

function ssoCodeHash(string $code, string $challenge): string
{
    // Keep existing codes redeemable while separating the two exchange modes.
    return hash('sha256', $challenge === '' ? $code : "pkce-s256:$code:$challenge");
}

function createSsoCode(PDO $pdo, int $userId, string $redirect, string $clientId, string $challenge = ''): string
{
    $code = bin2hex(random_bytes(32));
    storeSsoCode($pdo, ssoCodeHash($code, $challenge), $userId, $redirect, $clientId);
    ssoEvent($pdo, $clientId, 'code', 'ok', $userId);
    error_log('SSO code issued for client ' . preg_replace('/[^a-zA-Z0-9_-]/', '', $clientId));
    return $code;
}

function storeSsoCode(PDO $pdo, string $hash, int $userId, string $redirect, string $clientId): void
{
    $pdo->prepare('DELETE FROM sso_codes WHERE expires_at <= NOW() LIMIT 100')->execute();
    $pdo->prepare('INSERT INTO sso_codes (code_hash, user_id, client_id, redirect_uri, expires_at)
        VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 90 SECOND))')
        ->execute([$hash, $userId, $clientId, $redirect]);
}

function exchangeSsoCode(PDO $pdo, array $client, string $code, string $redirect, ?string $verifier = null): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $code) || !integrationCallbackAllowed($client, 'sso_callbacks', $redirect)) {
        return null;
    }
    if (!empty($client['managed']) && $verifier === null) return null;
    if ($verifier !== null && !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
        return null;
    }
    $challenge = $verifier === null ? '' : rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $result = consumeSsoCode($pdo, ssoCodeHash($code, $challenge), $client['id'], $redirect,
        static fn(int $userId): array => generateUserCoreToken($pdo, $userId, 30, $client));
    error_log('SSO exchange ' . ($result ? 'succeeded' : 'rejected') . ' for client ' . preg_replace('/[^a-zA-Z0-9_-]/', '', $client['id']));
    return $result;
}

function consumeSsoCode(PDO $pdo, string $hash, string $clientId, string $redirect, callable $issueSession): ?array
{
    $lookup = $pdo->prepare('SELECT user_id FROM sso_codes WHERE code_hash = ? AND client_id = ? AND expires_at > NOW()');
    $lookup->execute([$hash, $clientId]);
    $userId = $lookup->fetchColumn();
    if ($userId === false) {
        return null;
    }

    $pdo->beginTransaction();
    try {
        // Account updates and session revocation acquire the user lock first.
        $user = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $user->execute([$userId]);
        if (!$user->fetchColumn()) {
            $pdo->rollBack();
            return null;
        }

        $stmt = $pdo->prepare('SELECT user_id, redirect_uri FROM sso_codes
            WHERE code_hash = ? AND client_id = ? AND expires_at > NOW() FOR UPDATE');
        $stmt->execute([$hash, $clientId]);
        $row = $stmt->fetch();
        if (!$row || (int)$row['user_id'] !== (int)$userId || $row['redirect_uri'] !== $redirect) {
            $pdo->rollBack();
            return null;
        }

        if (!empty(integrationClients()[$clientId]['require_mfa']) && !coreUserFactor($pdo,(int)$userId)) {
            $pdo->rollBack();
            return null;
        }
        $pdo->prepare('DELETE FROM sso_codes WHERE code_hash = ?')->execute([$hash]);
        $token = $issueSession((int)$userId);
        $pdo->commit();
        return $token;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
