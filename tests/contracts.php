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

require_once __DIR__.'/../includes/sso_email.php';
$emailClient = ['id'=>'emailtest','managed'=>true,'require_mfa'=>false,'scopes'=>'email'];
$captured = '';
CoreExternalTransport::useTestAdapters(null,static function($recipient,$subject,$body) use (&$captured): array {
    $captured = $body;
    return ['success'=>true];
});
$fresh->exec('UPDATE users SET email_verified_at=NOW() WHERE id=1');
$address = $fresh->query('SELECT email FROM users WHERE id=1')->fetchColumn();
foreach (['otp','link'] as $mode) {
    $request = requestSsoEmail($fresh,$emailClient,$address,$callback);
    expect(preg_match('/([0-9]{8}).*#venux_login=([a-f0-9]{64})/s',$captured,$matches)===1,'Email login message missing');
    $proof = $mode==='otp' ? $matches[1] : $matches[2];
    expect(verifySsoEmail($fresh,$emailClient,$request,$proof,null)['success'],'Email sign-in failed');
    expect(!verifySsoEmail($fresh,$emailClient,$request,$matches[1],null)['success'],'Email challenge reused');
}
$browser = createCoreBrowserSession($fresh, 1);
$pending = createSsoCode($fresh, 1, $callback, $id, $challenge);
$first = generateUserCoreToken($fresh, 1)['token'];
$second = generateUserCoreToken($fresh, 1)['token'];
expect(logoutCoreAccount($fresh, hash('sha256',$browser), true), 'Browser logout failed');
expect(activeCoreUserId($fresh,$first) === null && activeCoreUserId($fresh,$second) === null, 'Sibling session survived');
expect(exchangeSsoCode($fresh,$client,$pending,$callback,$verifier) === null, 'Code survived logout');
$webhookKey = hash('sha256','test-only');
$fresh->prepare("INSERT INTO sso_services(client_id,label,callbacks,key_hash,scopes,lifetime_days,webhook)
    VALUES ('hooks','Hook test','[]',?,'',1,'https://8.8.8.8/test')")->execute([$webhookKey]);
$hookClient = ['managed'=>true,'id'=>'hooks'];
generateUserCoreToken($fresh,1,1,$hookClient);
generateUserCoreToken($fresh,1,1,$hookClient);
$logout = generateUserCoreToken($fresh,1)['token'];
logoutCoreAccount($fresh,coreTokenDigest($logout));
expect((int)$fresh->query('SELECT COUNT(*) FROM sso_deliveries')->fetchColumn()===1,'Expected one event per client');
CoreExternalTransport::useTestAdapters(static function(string $url, array $options) use ($webhookKey): array {
    $headers = $options[CURLOPT_HTTPHEADER];
    $timestamp = substr($headers[1],strlen('X-Venux-Time: '));
    $payload = $options[CURLOPT_POSTFIELDS];
    $mac = hash_hmac('sha256', $timestamp.'.'.$payload,hash('sha256','webhook:'.$webhookKey,true));
    expect($headers[2]==='X-Venux-Signature: '.$mac,'Invalid webhook signature');
    expect(json_decode($payload,true)['event']==='session.revoked_all','Missing global logout event');
    return ['', '', 204];
});
sendSsoDeliveries($fresh);
expect((int)$fresh->query('SELECT COUNT(*) FROM sso_deliveries WHERE sent_at IS NOT NULL')->fetchColumn()===1,'Delivery failed');
$newToken = generateUserCoreToken($fresh, 1)['token'];
expect(!logoutCoreAccount($fresh,coreTokenDigest($first)), 'Stale token accepted');
expect(activeCoreUserId($fresh,$newToken) === 1, 'Stale logout revoked a fresh session');
