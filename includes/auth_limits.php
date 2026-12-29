<?php

if (!defined('VENUX_CORE')) {
    exit;
}

// Reserve an attempt with a single conditional write, including concurrent requests.
function reserveCoreAttempt(PDO $pdo, string $scope, string $identity, int $maximum, int $seconds): bool
{
    $key = hash('sha256', $scope . ':' . $identity);
    $pdo->prepare('INSERT IGNORE INTO core_auth_limits (bucket, started_at, requests) VALUES (?, NOW(), 0)')
        ->execute([$key]);
    $stmt = $pdo->prepare("UPDATE core_auth_limits
        SET requests = IF(started_at <= DATE_SUB(NOW(), INTERVAL {$seconds} SECOND), 1, requests + 1),
            started_at = IF(started_at <= DATE_SUB(NOW(), INTERVAL {$seconds} SECOND), NOW(), started_at)
        WHERE bucket = ? AND (requests < ? OR started_at <= DATE_SUB(NOW(), INTERVAL {$seconds} SECOND))");
    $stmt->execute([$key, $maximum]);
    return $stmt->rowCount() === 1;
}

function clearCoreAttempts(PDO $pdo, string $scope, string $identity): void
{
    $pdo->prepare('DELETE FROM core_auth_limits WHERE bucket = ?')->execute([hash('sha256', $scope . ':' . $identity)]);
}

function coreAsciiDigits(string $value): string
{
    return strtr($value, array_combine(
        preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
        str_split('01234567890123456789')
    ));
}

function corePhone(string $value): string
{
    $value = preg_replace('/[\s-]+/u', '', coreAsciiDigits(trim($value))) ?? '';
    return preg_replace('/^(?:\+98|0098|98)(?=9[0-9]{9}$)/D', '0', $value) ?? '';
}

function coreClientIp(): string
{
    $peer = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($peer, FILTER_VALIDATE_IP)) {
        return '0.0.0.0';
    }
    // Only consult headers set by explicitly configured proxies.
    $trusted = array_map('trim', explode(',', getenv('VENUX_TRUSTED_PROXIES') ?: ''));
    if (in_array($peer, $trusted, true)) {
        $forwarded = trim($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if ($forwarded === '') {
            $chain = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            foreach (array_reverse($chain) as $hop) {
                if (!in_array($hop, $trusted, true)) {
                    $forwarded = $hop;
                    break;
                }
            }
        }
        if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }
    }
    return $peer;
}

function coreRecoveryClientIp(?array $authenticatedBrowserService): string
{
    $forwarded = $_SERVER['HTTP_X_VENUX_CLIENT_IP'] ?? '';
    return $authenticatedBrowserService !== null && filter_var($forwarded, FILTER_VALIDATE_IP)
        ? $forwarded : coreClientIp();
}
