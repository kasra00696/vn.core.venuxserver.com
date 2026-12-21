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

function verifySsoEmail(PDO $pdo, array $client, string $request, string $proof, mixed $otp): array
{
    $failed = ['success'=>false,'message'=>'کد ورود نامعتبر یا منقضی است.'];
    if (!preg_match('/^[a-f0-9]{48}$/D',$request) || !preg_match('/^(?:[0-9]{8}|[a-f0-9]{64})$/D',$proof)
        || !reserveCoreAttempt($pdo,'email-proof',$request,6,300)) return $failed;
    $query = $pdo->prepare('SELECT user_id FROM sso_email_login WHERE request_id=? AND client_id=? AND expires_at>NOW()');
    $query->execute([$request,$client['id']]);
    $id = (int)$query->fetchColumn();
    if (!$id) return $failed;
    $pdo->beginTransaction();
    try {
        $account = $pdo->prepare("SELECT id,uuid,username,display_name,email,phone,is_verified FROM users
            WHERE id=? AND status='active' AND email_verified_at IS NOT NULL FOR UPDATE");
        $account->execute([$id]);
        $user = $account->fetch();
        $row = $pdo->prepare('SELECT * FROM sso_email_login WHERE request_id=? AND user_id=? AND client_id=? AND expires_at>NOW() FOR UPDATE');
        $row->execute([$request,$id,$client['id']]);
        $entry = $row->fetch();
        if (!$user || !$entry || $entry['destination']!==$user['email']) return $failed;
        $valid = strlen($proof)===8
            ? hash_equals($entry['otp_hash'],passwordResetOtpDigest('login-'.$request,$proof))
            : hash_equals($entry['link_hash'],hash('sha256',$proof));
        if (!$valid) return $failed;
        $factor = coreUserFactor($pdo,$id);
        if (!$factor && $client['require_mfa']) return $failed;
        if ($factor && !coreAcceptFactor($pdo,$id,$factor,$otp)) {
            return ['success'=>false,'error_code'=>'OTP_REQUIRED','message'=>'کد برنامهٔ رمزساز را وارد کنید.'];
        }
        $pdo->prepare('DELETE FROM sso_email_login WHERE request_id=?')->execute([$request]);
        $token = generateUserCoreToken($pdo,$id,30,$client);
        logUserActivity($pdo,$id,'email_login');
        $pdo->commit();
        return ['success'=>true,'user'=>$user,'token_data'=>$token];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
