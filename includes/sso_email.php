<?php
if (!defined('VENUX_CORE')) exit;
require_once __DIR__.'/../modules/password_reset/service.php';

function requestSsoEmail(PDO $pdo, array $client, string $email, string $redirect): string
{
    $request = bin2hex(random_bytes(24));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)
        || !reserveCoreAttempt($pdo,'email-login',mb_strtolower($email),4,900)
        || !reserveCoreAttempt($pdo,'email-service',$client['id'],100,600)) return $request;
    $lookup = $pdo->prepare("SELECT * FROM users WHERE email=? AND email_verified_at IS NOT NULL AND status='active'");
    $lookup->execute([$email]);
    $user = $lookup->fetch();
    if (!$user) return $request;
    $otp = (string)random_int(10000000,99999999);
    $link = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO sso_email_login(request_id,client_id,user_id,destination,otp_hash,link_hash,expires_at)
        VALUES (?,?,?,?,?,?,NOW()+INTERVAL 5 MINUTE)')->execute([
            $request,$client['id'],$user['id'],$user['email'],passwordResetOtpDigest('login-'.$request,$otp),hash('sha256',$link)
        ]);
    try {
        $sent = sendPasswordResetEmail($pdo,$user,$otp,5,false,$redirect.'#venux_login='.$link);
        if (!$sent['success']) throw new RuntimeException('Email delivery failed');
    } catch (Throwable $e) {
        $pdo->prepare('DELETE FROM sso_email_login WHERE request_id=?')->execute([$request]);
        coreIncident($pdo,'sso.email',$e);
    }
    return $request;
}

function requestSsoSms(PDO $pdo, array $client, string $phone): string
{
    require_once __DIR__.'/kavenegar.php';
    $request = bin2hex(random_bytes(24));
    foreach ([['sms-login-client', $client['id'], 1000, 600, 'service_limited'],
        ['sms-login-minute', $phone, 1, 60, 'resend_limited'],
        ['sms-login', $phone, 4, 900, 'account_limited']] as [$scope, $key, $maximum, $seconds, $outcome]) {
        if (!reserveCoreAttempt($pdo, $scope, $key, $maximum, $seconds)) {
            ssoEvent($pdo, $client['id'], 'sms.request', $outcome);
            return $request;
        }
    }
    $lookup = $pdo->prepare("SELECT id FROM users WHERE phone=? AND status='active'");
    $lookup->execute([$phone]);
    $id = (int)$lookup->fetchColumn();
    if (!$id) {
        ssoEvent($pdo, $client['id'], 'sms.request', 'account_unavailable');
        return $request;
    }

    $code = (string)random_int(100000,999999);
    $digest = passwordResetOtpDigest('sms-login-'.$request,$code);
    $pdo->prepare("INSERT INTO sso_sms_login(request_id,client_id,user_id,destination,otp_hash,expires_at)
        VALUES (?,?,?,?,?,NOW()+INTERVAL 3 MINUTE)
        ON DUPLICATE KEY UPDATE request_id=VALUES(request_id),destination=VALUES(destination),
            otp_hash=VALUES(otp_hash),expires_at=VALUES(expires_at)")
        ->execute([$request,$client['id'],$id,$phone,$digest]);
    try {
        $sent = sendKavenegarMobileVerification($pdo, $phone, $code, $id);
        ssoSmsLogEvent($pdo, $client['id'], $sent['log_id'] ?? null, $id);
        if (!$sent['success']) throw new RuntimeException('SMS lookup failed');
    } catch (Throwable $e) {
        $pdo->prepare('DELETE FROM sso_sms_login WHERE request_id=?')->execute([$request]);
        coreIncident($pdo,'sso.sms',$e);
        ssoEvent($pdo,$client['id'],'sms.delivery','failed',$id);
        return $request;
    }
    ssoEvent($pdo, $client['id'], 'sms.delivery', 'accepted', $id);
    return $request;
}

function verifySsoEmail(PDO $pdo, array $client, string $request, string $proof, mixed $otp): array
{
    return verifySsoChallenge($pdo,$client,$request,$proof,$otp,false);
}

function verifySsoChallenge(PDO $pdo, array $client, string $request, string $proof, mixed $otp, bool $sms): array
{
    $table = $sms ? 'sso_sms_login' : 'sso_email_login';
    $field = $sms ? 'phone' : 'email';
    $pattern = $sms ? '/^[0-9]{6}$/D' : '/^(?:[0-9]{8}|[a-f0-9]{64})$/D';
    $failed = ['success'=>false,'message'=>'کد ورود نامعتبر یا منقضی است.'];
    if (!preg_match('/^[a-f0-9]{48}$/D',$request) || !preg_match($pattern,$proof)) return $failed;
    $query = $pdo->prepare("SELECT user_id FROM $table WHERE request_id=? AND client_id=? AND expires_at>NOW()");
    $query->execute([$request,$client['id']]);
    $id = (int)$query->fetchColumn();
    if (!$id || !reserveCoreAttempt($pdo,$field.'-proof',$request,$sms ? 5 : 6,300)) return $failed;
    $pdo->beginTransaction();
    try {
        $verifiedEmail = $sms ? '' : ' AND email_verified_at IS NOT NULL';
        $account = $pdo->prepare("SELECT id,uuid,username,display_name,email,phone,is_verified FROM users
            WHERE id=? AND status='active' {$verifiedEmail} FOR UPDATE");
        $account->execute([$id]);
        $user = $account->fetch();
        $row = $pdo->prepare("SELECT * FROM $table WHERE request_id=? AND user_id=? AND client_id=? AND expires_at>NOW() FOR UPDATE");
        $row->execute([$request,$id,$client['id']]);
        $entry = $row->fetch();
        if (!$user || !$entry || $entry['destination']!==$user[$field]) return $failed;
        if ($sms) {
            $valid = hash_equals($entry['otp_hash'],passwordResetOtpDigest('sms-login-'.$request,$proof));
        } else {
            $valid = strlen($proof)===8
                ? hash_equals($entry['otp_hash'],passwordResetOtpDigest('login-'.$request,$proof))
                : hash_equals($entry['link_hash'],hash('sha256',$proof));
        }
        if (!$valid) return $failed;
        $factor = coreUserFactor($pdo,$id);
        if (!$factor && !empty($client['require_mfa'])) return $failed;
        if ($factor && !coreAcceptFactor($pdo,$id,$factor,$otp)) {
            return ['success'=>false,'error_code'=>'OTP_REQUIRED','message'=>'کد برنامهٔ رمزساز را وارد کنید.'];
        }
        $pdo->prepare("DELETE FROM $table WHERE request_id=?")->execute([$request]);
        if ($sms) {
            $pdo->prepare('UPDATE users SET phone_verified_at=NOW() WHERE id=? AND phone_verified_at IS NULL')->execute([$id]);
        }
        $token = generateUserCoreToken($pdo,$id,30,$client);
        logUserActivity($pdo,$id,$sms ? 'sms_login' : 'email_login');
        $pdo->commit();
        return ['success'=>true,'user'=>$user,'token_data'=>$token];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
