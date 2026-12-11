<?php

if (!defined('VENUX_CORE')) {
    exit;
}

function integrationClients(): array
{
    static $clients;
    if ($clients === null) {
        $path = __DIR__ . '/../config/integrations.local.php';
        $clients = is_file($path) ? require $path : [];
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

function integrationClient(string $permission): ?array
{
    $header = coreAuthorizationHeader();
    if (!preg_match('/^Service ([a-z0-9_-]{1,64}):([a-f0-9]{64})$/D', $header, $matches)) {
        return null;
    }
    $client = integrationClients()[$matches[1]] ?? null;
    if (!$client || !hash_equals((string)($client['key_hash'] ?? ''), hash('sha256', $matches[2]))) {
        return null;
    }
    if (!in_array($permission, $client['permissions'] ?? [], true)) {
        return null;
    }
    return ['id' => $matches[1]] + $client;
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

function apiResponse(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function apiError(int $status, string $message): void
{
    apiResponse($status, ['success' => false, 'message' => $message]);
}
