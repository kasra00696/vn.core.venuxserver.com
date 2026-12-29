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
$fresh->exec("INSERT INTO sso_sms_clients(client_id) VALUES ('hooks')");
$fresh->exec("UPDATE users SET phone='09121112233',phone_verified_at=NULL WHERE id=1");
$smsClient = $hookClient + ['require_mfa'=>false,'scopes'=>''];
$proof = '';
CoreExternalTransport::useTestAdapters(static function($url,$options) use (&$proof): array {
    parse_str($options[CURLOPT_POSTFIELDS],$payload);
    expect(str_ends_with($url, '/verify/lookup.json') && $payload['template'] === 'VenuxMobileVerify',
        'SMS sign-in did not use the mobile verification template');
    $proof = $payload['token'];
    return ['{"return":{"status":200},"entries":[{"messageid":456}]}','',200];
});
$smsId = requestSsoSms($fresh,$smsClient,'09121112233');
expect(strlen($proof)===6,'SMS not dispatched');
$fresh->prepare('INSERT INTO core_user_factors(user_id,secret,last_step) VALUES (1,?,0)')->execute([random_bytes(20)]);
$secondFactor = verifySsoChallenge($fresh,$smsClient,$smsId,$proof,null,true);
expect(($secondFactor['error_code'] ?? '')==='OTP_REQUIRED','SMS skipped MFA');
expect($fresh->query('SELECT phone_verified_at FROM users WHERE id=1')->fetchColumn() === null,
    'Phone was verified before the second factor');
$fresh->exec('DELETE FROM core_user_factors WHERE user_id=1');
expect(verifySsoChallenge($fresh,$smsClient,$smsId,$proof,null,true)['success'], 'Unverified registered phone could not sign in');
expect($fresh->query('SELECT phone_verified_at FROM users WHERE id=1')->fetchColumn() !== null,
    'Completed SMS sign-in did not verify the registered phone');
expect(!verifySsoChallenge($fresh,$smsClient,$smsId,$proof,null,true)['success'], 'SMS challenge reused');
$smsId = bin2hex(random_bytes(24));
$fresh->prepare("INSERT INTO sso_sms_login(request_id,client_id,user_id,destination,otp_hash,expires_at) VALUES (?,?,1,?,?,NOW()+INTERVAL 3 MINUTE)")->execute([$smsId,$smsClient['id'],'09121112233',passwordResetOtpDigest('sms-login-'.$smsId,$proof)]);
for ($attempt=0;$attempt<5;$attempt++) {
    expect(!verifySsoChallenge($fresh,$smsClient,$smsId,'000000',null,true)['success'],'Invalid SMS accepted');
}
$fresh->exec('DELETE FROM core_user_factors WHERE user_id=1');
expect(!verifySsoChallenge($fresh,$smsClient,$smsId,$proof,null,true)['success'],'SMS attempt cap ignored');

require_once __DIR__ . '/../includes/account_security.php';
$proof = '';
expect(sendCoreContactCode($fresh, ['id' => 1], 'phone', '09121112233', '012345') && $proof === '012345',
    'Phone verification did not send its code through the mobile template');

saveSystemSettings($fresh, [
    'password_reset_sms_use_lookup' => '0',
    'password_reset_sms_lookup_template' => 'oldreset',
    'kavenegar_mobile_verification_template' => 'AlternateMobileVerify',
]);
$recoveryAttempts = 0;
CoreExternalTransport::useTestAdapters(static function (string $url, array $options) use (&$recoveryAttempts): array {
    $recoveryAttempts++;
    parse_str($options[CURLOPT_POSTFIELDS], $payload);
    expect(str_ends_with($url, '/verify/lookup.json') && $payload['template'] === 'AlternateMobileVerify',
        'Password reset did not use the configured mobile verification template');
    return ['{"return":{"status":424}}', '', 424];
});
$failedRecovery = initiatePasswordReset($fresh, '09121112233', 'sms', '192.0.2.11');
$lookup = $fresh->prepare('SELECT request_id FROM core_recovery_challenges WHERE public_id = ?');
$lookup->execute([$failedRecovery['request_id']]);
expect($failedRecovery['success'] && $recoveryAttempts === 1 && !$lookup->fetchColumn(),
    'A rejected recovery template produced a usable challenge or attempted a second SMS');

generateUserCoreToken($fresh,1,1,$hookClient);
generateUserCoreToken($fresh,1,1,$hookClient);
$logout = generateUserCoreToken($fresh,1)['token'];
logoutCoreAccount($fresh,coreTokenDigest($logout));
expect((int)$fresh->query('SELECT COUNT(*) FROM sso_sms_login')->fetchColumn()===0,'SMS survived logout');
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
