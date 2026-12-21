<?php

if (!defined('VENUX_CORE')) {
    exit;
}

// Copy to integrations.local.php and configure each server-to-server client.
return [
    'store' => [
        'key_hash' => '',
        'permissions' => ['invoices.create', 'invoices.read', 'sso.exchange'],
        'payment_callbacks' => ['https://store.venuxserver.com/payment/return'],
        'sso_callbacks' => ['https://store.venuxserver.com/auth/return'],
        // Set sso_pkce to true to allow PKCE exchange and passive session checks.
        // Add sso.browser_session for integrations that establish Core browser sessions from API login.
        // Set sso_frame_origins to the HTTPS origins allowed to embed the passive check.
        // Add sms.send, sms.status, sms.credit or wallet.topup only when needed.
        // Direct balance changes require explicit wallet.deposit or wallet.withdraw grants.
        'sms_per_minute' => 20,
    ],
];
