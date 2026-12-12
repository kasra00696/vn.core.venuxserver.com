<?php

require_once __DIR__ . '/auth.php';

function walletContinuationRequested(string $redirectUri): bool
{
    return $redirectUri === '' && ($_GET['continue'] ?? '') === 'wallet';
}

function walletContinuationQuery(?string $flow = null): string
{
    $flow ??= is_string($_GET['wallet_flow'] ?? null) ? $_GET['wallet_flow'] : '';
    return '?continue=wallet' . (preg_match('/^[a-f0-9]{32}$/D', $flow) ? '&wallet_flow=' . $flow : '');
}

function rememberWalletDestination(string $number, string $result): string
{
    startSecureSession();
    if ($number === '') {
        return '';
    }
    $flows = $_SESSION['wallet_destinations'] ?? [];
    $flows = array_filter($flows, static fn(array $flow): bool => $flow['until'] > time());
    $flow = bin2hex(random_bytes(16));
    $flows[$flow] = ['number' => $number, 'result' => $result, 'until' => time() + 1800];
    $_SESSION['wallet_destinations'] = array_slice($flows, -20, null, true);
    return $flow;
}

function walletDestination(): string
{
    startSecureSession();
    $flow = $_GET['wallet_flow'] ?? '';
    $flow = is_string($flow) && preg_match('/^[a-f0-9]{32}$/D', $flow) ? $flow : '';
    $destination = $_SESSION['wallet_destinations'][$flow] ?? [];
    unset($_SESSION['wallet_destinations'][$flow]);
    $query = ($destination['until'] ?? 0) > time() ? http_build_query(array_filter([
        'invoice' => $destination['number'] ?? '',
        'result' => $destination['result'] ?? '',
    ])) : '';
    return '/user_wallet.php' . ($query === '' ? '' : '?' . $query);
}
