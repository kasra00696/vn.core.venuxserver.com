<?php

if (!defined('VENUX_CORE')) {
    exit;
}

require_once __DIR__.'/telemetry.php';

require_once __DIR__.'/sso_center.php';

function integrationClients(): array
{
    static $clients;
    if ($clients === null) {
        $path = __DIR__ . '/../config/integrations.local.php';
        $clients = ssoServices(getDBConnection(), withVenuxBrowserClients(is_file($path) ? require $path : []));
    }
    return $clients;
}

function paymentIntegrationClient(string $id): array
{
    $client = integrationClients()[$id] ?? [];
    if ($id === 'vnserver') {
        $client['payment_callbacks'][] = 'https://new.venuxserver.com/order/callback';
    }
    return $client;
}

function withVenuxBrowserClients(array $clients): array
{
    $storage = $clients['vstorage'] ?? [];
    if (($storage['first_party_browser_sso'] ?? true) === true) {
        $storage['permissions'] = array_values(array_unique([...($storage['permissions'] ?? []), 'sso.exchange']));
        $storage['sso_callbacks'] = array_values(array_unique([...($storage['sso_callbacks'] ?? []),
            'https://vstorage.venuxserver.com/auth/callback']));
        $storage['sso_pkce'] ??= true;
        $clients['vstorage'] = $storage;
    }

    $sales = $clients['vnserver'] ?? [];
    $callback = 'https://new.venuxserver.com/auth/callback';
    if (($sales['first_party_browser_sso'] ?? true) === true && ($sales['sso_pkce'] ?? false) === true
        && in_array('sso.exchange', $sales['permissions'] ?? [], true)
        && integrationCallbackAllowed($sales, 'sso_callbacks', $callback)
        && !in_array('sso.browser_session', $sales['permissions'], true)) {
        $sales['permissions'][] = 'sso.browser_session';
        $sales['sso_browser_session_callbacks'] = [$callback];
        $clients['vnserver'] = $sales;
    }

    return $clients;
}

function coreAuthorizationHeader(): string
{
    $headers = function_exists('getallheaders') ? (array)getallheaders() : [];
    return ($_SERVER['HTTP_AUTHORIZATION'] ?? '') ?: (
        ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '') ?: (array_change_key_case($headers)['authorization'] ?? '')
    );
}

function fileSsoKeySetting(string $id): string
{
    return 'sso_key_hash_' . rtrim(strtr(base64_encode(hash('sha256', $id, true)), '+/', '-_'), '=');
}

function integrationClient(string $permission): ?array
{
    $header = coreAuthorizationHeader();
    if (!preg_match('/^Service ([a-z0-9_-]{1,64}):([a-f0-9]{64})$/D', $header, $matches)) {
        return null;
    }
    $id = $matches[1];
    $client = integrationClients()[$id] ?? null;
    if (!$client || !in_array($permission, $client['permissions'] ?? [], true)) {
        return null;
    }

    $digest = $client['key_hash'] ?? '';
    if (empty($client['managed']) && in_array($permission, ['sso.browser_session', 'sso.exchange'], true)) {
        $check = getDBConnection()->prepare('SELECT setting_value FROM system_settings WHERE setting_key=?');
        $check->execute([fileSsoKeySetting($id)]);
        $configuredDigest = $check->fetchColumn();
        if ($configuredDigest !== false) {
            $digest = $configuredDigest;
        }
    }
    if (!hash_equals((string)$digest, hash('sha256', $matches[2]))) {
        return null;
    }
    return ['id' => $id] + $client;
}

function isHttpsCallback(string $url): bool
{
    $parts = parse_url($url);
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && ($parts['scheme'] ?? '') === 'https'
        && !empty($parts['host'])
        && !isset($parts['user'])
        && !isset($parts['pass'])
        && !isset($parts['fragment'])
        && !str_contains($url, '\\')
        && !preg_match('/[\x00-\x20\x7f]/', $url);
}

function integrationCallbackAllowed(array $client, string $field, string $url): bool
{
    return isHttpsCallback($url) && in_array($url, $client[$field] ?? [], true);
}

function integrationRedirect(string $url, array $params): void
{
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params), true, 303);
    exit;
}

function apiResponse(int $status, array $body): never
{
    if (!headers_sent()) header('X-Request-ID: '.coreRequestId());
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function apiError(int $status, string $message): never
{
    apiResponse($status, ['success' => false, 'message' => $message]);
}

function apiContentType(): string
{
    return strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
}

function apiRequestBody(): array
{
    $contentType = apiContentType();
    if (in_array($contentType, ['application/x-www-form-urlencoded', 'multipart/form-data'], true)) {
        return $_POST;
    }

    $raw = ltrim((string)file_get_contents('php://input'), " \t\r\n");
    if ($contentType !== 'application/json' && !str_starts_with($raw, '{') && !str_starts_with($raw, '[')) {
        return $_POST;
    }
    $body = json_decode($raw, true, 32);
    if (!str_starts_with($raw, '{') || !is_array($body)) {
        apiError(400, 'Invalid JSON object');
    }
    return $body;
}

function apiPositiveInteger(mixed $value, string $field, int $max = PHP_INT_MAX): int
{
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)
        || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['max_range' => $max]]) === false) {
        apiError(400, 'Invalid ' . $field);
    }
    return (int)$value;
}

function apiListUserId(array $data, ?int $authenticatedUser): int
{
    if ($authenticatedUser !== null && !array_key_exists('user_id', $data)) {
        return $authenticatedUser;
    }
    $requestedUser = apiPositiveInteger($data['user_id'] ?? null, 'user_id');
    if ($authenticatedUser !== null && $requestedUser !== $authenticatedUser) {
        apiError(403, 'Access to requested user denied');
    }
    return $requestedUser;
}

function apiCursorPage(array $rows, int $limit): array
{
    $next = null;
    if (count($rows) > $limit) {
        array_pop($rows);
        $next = (int)$rows[array_key_last($rows)]['id'];
    }
    return [$rows, $next];
}
