<?php

if (!defined('VENUX_CORE')) {
    exit;
}

const CORE_BROWSER_COOKIE = '__Host-venux_browser';
const CORE_BROWSER_SESSION_DAYS = 90;

function coreBrowserSessionHash(): ?string
{
    $token = $_COOKIE[CORE_BROWSER_COOKIE] ?? '';
    return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) ? hash('sha256', $token) : null;
}

function setCoreBrowserSessionCookie(string $token): void
{
    setcookie(CORE_BROWSER_COOKIE, $token, [
        'expires' => $token === '' ? 1 : time() + CORE_BROWSER_SESSION_DAYS * 86400,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function createCoreBrowserSession(PDO $pdo, int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $metadata = getClientDetailedMetadata();
    $days = CORE_BROWSER_SESSION_DAYS;
    $pdo->prepare("INSERT INTO user_browser_sessions
        (session_hash, user_id, os, browser, device_type, created_at, last_used_at, expires_at)
        VALUES (?, ?, ?, ?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL {$days} DAY))")
        ->execute([hash('sha256', $token), $userId, $metadata['os'], $metadata['browser'], $metadata['device_type']]);
    return $token;
}

function resumeCoreBrowserSession(PDO $pdo, string $redirect, string $clientId, string $challenge, ?array $oidc = null): ?array
{
    $hash = coreBrowserSessionHash();
    if ($hash === null) {
        return null;
    }

    $lookup = $pdo->prepare('SELECT user_id FROM user_browser_sessions WHERE session_hash = ? AND expires_at > NOW()');
    $lookup->execute([$hash]);
    $userId = (int)$lookup->fetchColumn();
    if ($userId === 0) {
        setCoreBrowserSessionCookie('');
        return null;
    }

    $pdo->beginTransaction();
    try {
        // Lock the account first, as in code exchange and account revocation.
        $account = $pdo->prepare("SELECT id, username, display_name, is_verified
            FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $account->execute([$userId]);
        $user = $account->fetch();
        $session = $pdo->prepare('SELECT 1 FROM user_browser_sessions
            WHERE session_hash = ? AND user_id = ? AND expires_at > NOW() FOR UPDATE');
        $session->execute([$hash, $userId]);
        if (!$user || !$session->fetchColumn()) {
            $pdo->rollBack();
            setCoreBrowserSessionCookie('');
            return null;
        }

        $days = CORE_BROWSER_SESSION_DAYS;
        $pdo->prepare("UPDATE user_browser_sessions SET last_used_at = NOW(),
            expires_at = DATE_ADD(NOW(), INTERVAL {$days} DAY) WHERE session_hash = ?")->execute([$hash]);
        $code = $redirect === '' ? null : createSsoCode($pdo, $userId, $redirect, $clientId, $challenge);
        if ($oidc !== null) {
            $pdo->prepare('INSERT INTO sso_oidc(code_hash,nonce,scope) VALUES (?,?,?)')
                ->execute([ssoCodeHash($code,$challenge),$oidc['nonce'],$oidc['scope']]);
        }
        $pdo->commit();
        setCoreBrowserSessionCookie($_COOKIE[CORE_BROWSER_COOKIE]);
        return ['user' => $user, 'code' => $code];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function endCoreBrowserSession(PDO $pdo): void
{
    $hash = coreBrowserSessionHash();
    if ($hash !== null) {
        logoutCoreAccount($pdo, $hash, true);
    }
    setCoreBrowserSessionCookie('');
}
