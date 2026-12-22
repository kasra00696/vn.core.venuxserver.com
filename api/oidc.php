<?php
define('VENUX_CORE',true);
require_once __DIR__.'/../includes/client_auth.php';
header('Cache-Control: no-store');
header('Content-Type: application/json');
const ISSUER = 'https://core.venuxserver.com';
function oidcEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes),'+/','-_'),'=');
}

function oidcError(string $error, int $status=400): never
{
    apiResponse($status,['error'=>$error]);
}

function oidcKey(): array
{
    $file = getenv('VENUX_OIDC_KEY_FILE');
    $pem = $file ? @file_get_contents($file) : false;
    if ($pem === false) oidcError('temporarily_unavailable',503);
    $key = openssl_pkey_get_private($pem);
    $details = $key ? openssl_pkey_get_details($key) : [];
    if (!isset($details['rsa']) || $details['bits']<2048) oidcError('temporarily_unavailable',503);
    return [$key,[
        'kid'=>hash('sha256',$details['key']),'kty'=>'RSA','alg'=>'RS256','use'=>'sig',
        'n'=>oidcEncode($details['rsa']['n']),'e'=>oidcEncode($details['rsa']['e']),
    ]];
}

$action = $_GET['action'] ?? 'discovery';
$methods = match ($action) {
    'discovery', 'jwks' => ['GET', 'HEAD'],
    'authorize' => ['GET'],
    'userinfo' => ['GET', 'POST'],
    'token', 'introspect', 'revoke' => ['POST'],
    default => [],
};
if (!$methods) oidcError('invalid_request');
if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)) {
    header('Allow: ' . implode(', ', $methods));
    oidcError('invalid_request',405);
}

if ($action==='discovery') {
    $metadata = @file_get_contents(__DIR__.'/../.well-known/openid-configuration');
    if ($metadata === false) oidcError('temporarily_unavailable',503);
    echo $metadata;
    exit;
}
if ($action==='jwks') apiResponse(200,['keys'=>[oidcKey()[1]]]);
$pdo = getDBConnection();
set_exception_handler(static function (Throwable $e) use ($pdo): never {
    if ($pdo->inTransaction()) $pdo->rollBack();
    coreIncident($pdo,'oidc.api',$e);
    oidcError('temporarily_unavailable',503);
});
if ($action==='authorize') {
    oidcKey();
    $id = $_GET['client_id'] ?? '';
    $client = is_string($id) ? integrationClients()[$id] ?? null : null;
    if (empty($client['managed']) || !$client['enabled']) oidcError('invalid_client');
    $redirect = $_GET['redirect_uri'] ?? $_GET['return_to'] ?? '';
    if (!is_string($redirect) || ssoClientId($redirect) !== $id) {
        oidcError('invalid_request');
    }
    $state = $_GET['state'] ?? '';
    $challenge = $_GET['code_challenge'] ?? '';
    if (!is_string($state) || !preg_match('/^[A-Za-z0-9._~-]{16,256}$/D',$state)) {
        oidcError('invalid_request');
    }
    $nonce = $_GET['nonce'] ?? '';
    $scopes = is_string($_GET['scope'] ?? null) ? array_unique(explode(' ',$_GET['scope'])) : [];
    $allowed = array_intersect(['email','phone'],explode(',',$client['scopes']));
    if (!in_array('openid',$scopes,true) || array_diff($scopes,['openid','profile',...$allowed])) {
        integrationRedirect($redirect,compact('state')+['error'=>'invalid_scope']);
    }
    if (($_GET['response_type'] ?? '')!=='code' || ($_GET['code_challenge_method'] ?? '')!=='S256'
        || !is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/D',$challenge)
        || ($_GET['prompt'] ?? 'none')!=='none' || !is_string($nonce) || strlen($nonce)>256
        || !mb_check_encoding($nonce,'UTF-8')
        || isset($_GET['max_age']) || isset($_GET['request']) || isset($_GET['request_uri'])) {
        integrationRedirect($redirect,compact('state')+['error'=>'invalid_request']);
    }
    $result = resumeCoreBrowserSession($pdo,$redirect,$id,'oidc:'.$challenge,[
        'nonce'=>$nonce,'scope'=>implode(' ',$scopes),
    ]);
    integrationRedirect($redirect,compact('state')+($result?['code'=>$result['code']]:['error'=>'login_required']));
}
if ($action!=='userinfo') {
    $id = $_POST['client_id'] ?? '';
    $client = is_string($id) ? integrationClients()[$id] ?? null : null;
    $secret = $_POST['client_secret'] ?? null;
    if (empty($client['managed']) || !$client['enabled'] || !is_string($secret)
        || !hash_equals($client['key_hash'],hash('sha256',$secret))) oidcError('invalid_client',401);
}
if ($action==='token') {
    [$key,$public] = oidcKey();
    $redirect = $_POST['redirect_uri'] ?? '';
    $verifier = $_POST['code_verifier'] ?? '';
    $code = $_POST['code'] ?? '';
    if (($_POST['grant_type'] ?? '')!=='authorization_code' || !is_string($redirect)
        || !integrationCallbackAllowed($client,'sso_callbacks',$redirect)
        || !is_string($verifier) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D',$verifier)
        || !is_string($code) || !preg_match('/^[a-f0-9]{64}$/D',$code)) oidcError('invalid_grant');
    $hash = ssoCodeHash($code,'oidc:'.oidcEncode(hash('sha256',$verifier,true)));
    $query = $pdo->prepare('SELECT * FROM sso_oidc WHERE code_hash=?');
    $query->execute([$hash]);
    $grant = $query->fetch();
    if (!$grant) oidcError('invalid_grant');
    $token = consumeSsoCode($pdo,$hash,$id,$redirect,static function(int $user) use ($pdo,$key,$public,$grant,$client,$id) {
        $subject = $pdo->prepare('SELECT uuid FROM users WHERE id=?');
        $subject->execute([$user]);
        $claims = ['iss'=>ISSUER,'sub'=>$subject->fetchColumn(),'aud'=>$id,'iat'=>time(),'exp'=>time()+300];
        if ($grant['nonce']!=='') $claims['nonce']=$grant['nonce'];
        $header = ['alg'=>'RS256','typ'=>'JWT','kid'=>$public['kid']];
        $body = oidcEncode(json_encode($header,JSON_THROW_ON_ERROR)).'.'.oidcEncode(json_encode($claims,JSON_THROW_ON_ERROR));
        if (!openssl_sign($body,$signature,$key,OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed');
        $client['scopes'] = str_replace(' ',',',$grant['scope']);
        $access = generateUserCoreToken($pdo,$user,30,['id'=>$id]+$client);
        return ['token_type'=>'Bearer','access_token'=>$access['token'],'expires_in'=>$client['lifetime_days']*86400,
            'scope'=>$grant['scope'],'id_token'=>$body.'.'.oidcEncode($signature)];
    });
    if (!$token) oidcError('invalid_grant');
    apiResponse(200,$token);
}
$token = $action==='userinfo' ? coreBearerToken() : ($_POST['token'] ?? '');
if ($action === 'userinfo' && $token === '') {
    header('WWW-Authenticate: Bearer');
    oidcError('invalid_token',401);
}
if (!is_string($token) || $token === '') oidcError('invalid_request');
$lookup = $pdo->prepare("SELECT a.client_id,a.scopes,c.scopes allowed,u.uuid,u.display_name,u.username,u.email,u.phone,
    UNIX_TIMESTAMP(t.expires_at) exp FROM user_tokens t JOIN sso_access a ON a.token_id=t.id
    JOIN sso_services c ON c.client_id=a.client_id JOIN users u ON u.id=t.user_id
    WHERE t.token=? AND t.expires_at>NOW() AND c.enabled=1 AND u.status='active' AND FIND_IN_SET('openid',a.scopes)");
$lookup->execute([coreTokenDigest($token)]);
$row = $lookup->fetch();
if ($action==='userinfo') {
    if (!$row) {
        header('WWW-Authenticate: Bearer error="invalid_token"');
        oidcError('invalid_token',401);
    }
    $claims = ['sub'=>$row['uuid']];
    $requested = explode(',',$row['scopes']);
    if (in_array('profile',$requested,true)) {
        $claims += ['name'=>$row['display_name'],'preferred_username'=>$row['username']];
    }
    foreach (array_intersect($requested,explode(',',$row['allowed']),['email','phone']) as $field) {
        if ($row[$field]) $claims[$field==='phone'?'phone_number':'email']=$row[$field];
    }
    apiResponse(200,$claims);
}
$active = $row && $row['client_id']===$id;
if ($action==='introspect') {
    apiResponse(200,$active ? ['active'=>true,'client_id'=>$id,'sub'=>$row['uuid'],'exp'=>(int)$row['exp']] : ['active'=>false]);
}
if ($active) logoutCoreAccount($pdo,coreTokenDigest($token));
apiResponse(200,['scope'=>'global']);
