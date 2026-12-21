<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/client_auth.php';
require_once __DIR__ . '/includes/sso_browser_handoff.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: frame-ancestors 'none'");
header('Content-Type: text/plain; charset=utf-8');

header('X-Request-ID: '.coreRequestId());
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}

[$redirect, $state, $clientId, $challenge] = ssoBrowserRequest($method === 'POST');
$client = $clientId !== '' ? ssoPkceClient($clientId) : null;
if ($client === null) {
    http_response_code(400);
    exit('درخواست نشست مشترک نامعتبر است.');
}
$origin = ssoCallbackOrigin($redirect);

if ($method === 'GET') {
    if (($_GET['prompt'] ?? '') !== 'none' || $challenge === '') {
        http_response_code(400);
        exit('درخواست بررسی نشست مشترک نامعتبر است.');
    }

    if (in_array($origin, $client['sso_frame_origins'] ?? [], true)) {
        header('Content-Security-Policy: frame-ancestors ' . $origin);
    }

    $params = ['state' => $state];
    if (ssoBrowserHandoffAllowed($client, $redirect)) {
        $params['browser_challenge'] = ssoBrowserBinding(true);
    }
    try {
        $result = resumeCoreBrowserSession(getDBConnection(), $redirect, $clientId, $challenge);
        $params += $result === null ? ['error' => 'login_required'] : ['code' => $result['code']];
    } catch (Throwable $e) {
        error_log('Silent SSO session check failed');
        $params['error'] = 'temporarily_unavailable';
    }
    ssoEvent(getDBConnection(),$clientId,'silent',$params['error'] ?? 'ok',$result['user']['id'] ?? null);
    integrationRedirect($redirect, $params);
}

if (!ssoBrowserHandoffAllowed($client, $redirect)
    || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) {
    http_response_code(403);
    exit('مبدأ درخواست ساخت نشست مرورگر مجاز نیست.');
}

$code = $_POST['handoff_code'] ?? '';
$binding = ssoBrowserBinding();
if ($binding === null || !is_string($code) || !preg_match('/^[a-f0-9]{64}$/D', $code)) {
    integrationRedirect($redirect, ['state' => $state, 'error' => 'invalid_handoff']);
}

try {
    $pdo = getDBConnection();
    $session = consumeSsoCode($pdo, ssoHandoffHash($code, $binding, $state), $clientId, $redirect,
        static function (int $userId) use ($pdo): array {
            $token = createCoreBrowserSession($pdo, $userId);
            $previous = coreBrowserSessionHash();
            if ($previous !== null) {
                $pdo->prepare('DELETE FROM user_browser_sessions WHERE session_hash = ?')->execute([$previous]);
            }
            return ['token' => $token, 'user_id' => $userId];
        });
} catch (Throwable $e) {
    error_log('Browser handoff redemption failed');
    integrationRedirect($redirect, ['state' => $state, 'error' => 'temporarily_unavailable']);
}

ssoEvent($pdo,$clientId,'handoff',$session ? 'ok' : 'invalid_handoff',$session['user_id'] ?? null);
if ($session === null) {
    integrationRedirect($redirect, ['state' => $state, 'error' => 'invalid_handoff']);
}
setCoreBrowserSessionCookie($session['token']);
logUserActivity($pdo, $session['user_id'], 'browser_session_created', 'success', 'SSO client: ' . $clientId);
integrationRedirect($redirect, ['state' => $state, 'session' => 'created']);
