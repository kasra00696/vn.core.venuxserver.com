<?php

if (!defined('VENUX_CORE')) {
    exit;
}

function coreAdminFactor(PDO $pdo, int $adminId): ?array
{
    $stmt = $pdo->prepare('SELECT secret, last_step FROM admin_second_factors WHERE admin_id = ?');
    $stmt->execute([$adminId]);
    return $stmt->fetch() ?: null;
}

function coreTotpSetupKey(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($secret) as $byte) {
        $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    }
    $key = '';
    foreach (str_split($bits, 5) as $part) {
        $key .= $alphabet[bindec(str_pad($part, 5, '0'))];
    }
    return $key;
}

function coreTotpStep(string $secret, string $code): ?int
{
    $code = coreAsciiDigits(trim($code));
    if (!preg_match('/^[0-9]{6}$/D', $code)) {
        return null;
    }
    $current = intdiv(time(), 30);
    foreach ([$current, $current - 1, $current + 1] as $step) {
        $mac = hash_hmac('sha1', pack('N2', 0, $step), $secret, true);
        $offset = ord($mac[19]) & 15;
        $value = unpack('N', substr($mac, $offset, 4))[1] & 0x7fffffff;
        if (hash_equals(sprintf('%06d', $value % 1000000), $code)) {
            return $step;
        }
    }
    return null;
}

function consumeCoreAdminOtp(PDO $pdo, int $adminId, array $factor, string $code): bool
{
    $step = coreTotpStep($factor['secret'], $code);
    if ($step === null) {
        return false;
    }
    $stmt = $pdo->prepare('UPDATE admin_second_factors SET last_step = ? WHERE admin_id = ? AND secret = ? AND last_step < ?');
    $stmt->execute([$step, $adminId, $factor['secret'], $step]);
    return $stmt->rowCount() === 1;
}
