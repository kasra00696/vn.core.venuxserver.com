<?php
define('VENUX_CORE',true);
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/client_auth.php';
require_once __DIR__.'/../includes/webauthn/WebAuthn.php';
header('Cache-Control: no-store');
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    apiError(405, 'POST required');
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    apiError(403,'فرم منقضی شده است.');
}
$rp = 'core.venuxserver.com';
$mode = $_POST['mode'] ?? '';
if (!in_array($mode,['create','get','remove'],true)) {
    apiError(400,'عملیات کلید عبور نامعتبر است.');
}
function credentialBytes(string $field): string
{
    $value = $_POST[$field] ?? null;
    if (!is_string($value)) throw new DomainException();
    $bytes = base64_decode($value,true);
    if (!$bytes || strlen($bytes)>32768) throw new DomainException();
    return $bytes;
}
try {
    $pdo = getDBConnection();
    if (!reserveCoreAttempt($pdo,'passkey',coreClientIp(),30,600)) {
        header('Retry-After: 600');
        apiError(429,'درخواست مجاز نیست.');
    }
    $auth = new lbuchs\WebAuthn\WebAuthn('Venux',$rp,['none'],true);
    $browser = coreBrowserSessionHash();
    $user = $mode==='get' ? null : (resumeCoreBrowserSession($pdo,'','','')['user'] ?? null);
    if ($mode!=='get' && !$user) throw new DomainException();
    if ($mode!=='remove' && !isset($_POST['clientDataJSON'])) {
        $args = $user
            ? $auth->getCreateArgs((string)$user['id'],$user['username'],$user['display_name'] ?: $user['username'],90,true,true)
            : $auth->getGetArgs([],90,requireUserVerification:true);
        $_SESSION['webauthn'] = [
            'challenge'=>$auth->getChallenge()->getBinaryString(),'mode'=>$mode,
            'browser'=>$browser,'expires'=>time()+100,
        ];
        apiResponse(200,['success'=>true,'options'=>$args->publicKey]);
    }
    if ($mode!=='remove') {
        $flow = $_SESSION['webauthn'] ?? [];
        unset($_SESSION['webauthn']);
        $data = credentialBytes('clientDataJSON');
        $info = json_decode($data,true);
        if (($flow['expires'] ?? 0)<time() || $flow['mode']!==$mode || $flow['browser']!==$browser
            || !is_string($info['challenge'] ?? null)
            || ($info['origin'] ?? '')!=='https://'.$rp || !empty($info['crossOrigin'])) {
            throw new DomainException();
        }
    }
    if (!$user) {
        $digest = hash('sha256',credentialBytes('rawId'));
        $find = $pdo->prepare('SELECT user_id FROM sso_passkeys WHERE credential_hash=?');
        $find->execute([$digest]);
        $id = (int)$find->fetchColumn();
    } else {
        $id = (int)$user['id'];
    }
    $pdo->beginTransaction();
    $check = $pdo->prepare("SELECT password_hash FROM users WHERE id=? AND status='active' FOR UPDATE");
    $check->execute([$id]);
    $hash = $check->fetchColumn();
    if (!$hash) throw new DomainException();
    if ($user) {
        $active = $pdo->prepare('SELECT 1 FROM user_browser_sessions WHERE user_id=? AND session_hash=? AND expires_at>NOW() FOR UPDATE');
        $active->execute([$id,$browser]);
        $password = $_POST['password'] ?? null;
        if (!$active->fetchColumn() || !is_string($password) || !password_verify($password,$hash)) throw new DomainException();
    } else {
        $lookup = $pdo->prepare('SELECT * FROM sso_passkeys WHERE credential_hash=? AND user_id=? FOR UPDATE');
        $lookup->execute([$digest,$id]);
        $key = $lookup->fetch();
        if (!$key) throw new DomainException();
        $auth->processGet($data,credentialBytes('authenticatorData'),credentialBytes('signature'),
            $key['public_key'],$flow['challenge'],(int)$key['counter'],true);
    }
    $factor = coreUserFactor($pdo,$id);
    if ($factor && !coreAcceptFactor($pdo,$id,$factor,$_POST['otp'] ?? '')) {
        $pdo->rollBack();
        apiError(401,'کد تازهٔ برنامهٔ ورود دومرحله‌ای را وارد کنید.');
    }
    if ($mode==='remove') {
        $pdo->prepare('DELETE FROM sso_passkeys WHERE user_id=?')->execute([$id]);
    } elseif ($mode==='create') {
        $new = $auth->processCreate($data,credentialBytes('attestationObject'),$flow['challenge'],true);
        $pdo->prepare('INSERT INTO sso_passkeys(credential_hash,user_id,public_key,counter) VALUES (?,?,?,?)')
            ->execute([hash('sha256',$new->credentialId),$id,$new->credentialPublicKey,$new->signatureCounter ?? 0]);
    } else {
        $pdo->prepare('UPDATE sso_passkeys SET counter=? WHERE credential_hash=?')->execute([$auth->getSignatureCounter() ?? 0,$digest]);
        $cookie = createCoreBrowserSession($pdo,$id);
    }
    logUserActivity($pdo,$id,'passkey_'.$mode,'success');
    ssoEvent($pdo,'','passkey.'.$mode,'ok',$id);
    $pdo->commit();
    if (isset($cookie)) setCoreBrowserSessionCookie($cookie);
    apiResponse(200,['success'=>true]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (!$e instanceof DomainException && !$e instanceof lbuchs\WebAuthn\WebAuthnException) {
        coreIncident($pdo,'passkey',$e);
        apiError(503,'سرویس کلید عبور موقتاً در دسترس نیست.');
    }
    apiError(401,'تأیید کلید عبور انجام نشد. اطلاعات حساب و کلید را بررسی کنید.');
}
