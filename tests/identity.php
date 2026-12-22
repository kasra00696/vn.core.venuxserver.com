<?php
$databaseTimezone = $fresh->query('SELECT @@session.time_zone')->fetchColumn();
$phpTimezone = date_default_timezone_get();
try {
    date_default_timezone_set('UTC');
    $fresh->exec("SET SESSION time_zone = '+05:30'");
    $timeCheckToken = generateUserCoreToken($fresh, 1, 1);
    $timeCheck = $fresh->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM user_tokens WHERE token=?');
    $timeCheck->execute([coreTokenDigest($timeCheckToken['token'])]);
    expect(abs(86400 - (int)$timeCheck->fetchColumn()) <= 2, 'Token lifetime must use the database clock');
} finally {
    $fresh->prepare('SET SESSION time_zone = ?')->execute([$databaseTimezone]);
    date_default_timezone_set($phpTimezone);
}

$secret = random_bytes(20);
$fresh->prepare('INSERT INTO core_user_factors(user_id,secret,last_step) VALUES (1,?,0)')->execute([$secret]);
expect(!attemptClientLogin($fresh,'person','Test-new-passphrase1!')['success'],'Second factor was not enforced');
$step = intdiv(time(),30);
$mac = hash_hmac('sha1',pack('N2',0,$step),$secret,true);
$offset = ord($mac[19]) & 15;
$otp = sprintf('%06d',(unpack('N',substr($mac,$offset,4))[1] & 0x7fffffff)%1000000);
expect(attemptClientLogin($fresh,'person','Test-new-passphrase1!',false,$otp)['success'],'Second factor sign-in failed');
expect(!attemptClientLogin($fresh,'person','Test-new-passphrase1!',false,$otp)['success'],'Authenticator step reused');
$codes = issueRecoveryCodes($fresh,1);
expect(attemptClientLogin($fresh,'person','Test-new-passphrase1!',false,$codes[0])['success'],'Backup code rejected');
expect(!attemptClientLogin($fresh,'person','Test-new-passphrase1!',false,$codes[0])['success'],'Backup code reused');
$fresh->exec('DELETE FROM core_user_factors WHERE user_id=1');
