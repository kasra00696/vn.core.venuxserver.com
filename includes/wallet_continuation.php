<?php

require_once __DIR__ . '/auth.php';

function walletContinuationRequested(string $redirectUri): bool
{
    return $redirectUri === '' && ($_GET['continue'] ?? '') === 'wallet';
}

function rememberWalletDestination(string $number, string $result): void
{
    startSecureSession();
    $_SESSION['wallet_destination'] = ['number' => $number, 'result' => $result];
}

function walletDestination(): string
{
    startSecureSession();
    $destination = $_SESSION['wallet_destination'] ?? [];
    unset($_SESSION['wallet_destination']);
    $query = http_build_query(array_filter([
        'invoice' => $destination['number'] ?? '',
        'result' => $destination['result'] ?? '',
    ]));
    return '/user_wallet.php' . ($query === '' ? '' : '?' . $query);
}
