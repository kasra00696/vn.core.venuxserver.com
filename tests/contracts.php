<?php
require_once __DIR__ . '/../includes/sso.php';
foreach (['vnserver' => 'new', 'vstorage' => 'vstorage'] as $id => $site) {
    $callback = "https://{$site}.venuxserver.com/auth/callback";
    $client = ['id' => $id, 'sso_callbacks' => [$callback], 'sso_pkce' => true];
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $code = createSsoCode($fresh, 1, $callback, $id, $challenge);
    expect(exchangeSsoCode($fresh, $client, $code, $callback, $verifier) !== null, "SSO exchange failed for $id");
    expect(exchangeSsoCode($fresh, $client, $code, $callback, $verifier) === null, 'SSO code reused');
}
