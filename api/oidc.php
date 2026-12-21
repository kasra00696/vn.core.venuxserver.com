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
    if (!$file || !is_readable($file)) oidcError('temporarily_unavailable',503);
    $key = openssl_pkey_get_private(file_get_contents($file));
    $details = $key ? openssl_pkey_get_details($key) : [];
    if (!isset($details['rsa']) || $details['bits']<2048) oidcError('temporarily_unavailable',503);
    return [$key,[
        'kid'=>hash('sha256',$details['key']),'kty'=>'RSA','alg'=>'RS256','use'=>'sig',
        'n'=>oidcEncode($details['rsa']['n']),'e'=>oidcEncode($details['rsa']['e']),
    ]];
}

$action = $_GET['action'] ?? 'discovery';
if ($action==='discovery') {
    readfile(__DIR__.'/../.well-known/openid-configuration');
    exit;
}
if ($action==='jwks') apiResponse(200,['keys'=>[oidcKey()[1]]]);
$pdo = getDBConnection();
if ($action==='authorize') {
    oidcKey();
    [$redirect,$state,$id,$challenge] = ssoBrowserRequest();
    $client = integrationClients()[$id] ?? [];
    if (empty($client['managed']) || $id!==($_GET['client_id'] ?? null)) oidcError('invalid_client');
    $nonce = $_GET['nonce'] ?? '';
    $scopes = is_string($_GET['scope'] ?? null) ? array_unique(explode(' ',$_GET['scope'])) : [];
    $allowed = array_intersect(['email','phone'],explode(',',$client['scopes']));
    if (!in_array('openid',$scopes,true) || array_diff($scopes,['openid','profile',...$allowed])) {
        integrationRedirect($redirect,compact('state')+['error'=>'invalid_scope']);
    }
    if (($_GET['response_type'] ?? '')!=='code' || ($_GET['code_challenge_method'] ?? '')!=='S256'
        || ($_GET['prompt'] ?? 'none')!=='none' || !is_string($nonce) || strlen($nonce)>256
        || isset($_GET['max_age']) || isset($_GET['request']) || isset($_GET['request_uri'])) {
        integrationRedirect($redirect,compact('state')+['error'=>'invalid_request']);
    }
    $result = resumeCoreBrowserSession($pdo,$redirect,$id,'oidc:'.$challenge,[
        'nonce'=>$nonce,'scope'=>implode(' ',$scopes),
    ]);
    integrationRedirect($redirect,compact('state')+($result?['code'=>$result['code']]:['error'=>'login_required']));
}
if ($action!=='userinfo' && $_SERVER['REQUEST_METHOD']!=='POST') oidcError('invalid_request',405);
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
if (!in_array($action,['userinfo','introspect','revoke'],true)) oidcError('invalid_request');
$token = $action==='userinfo' ? coreBearerToken() : ($_POST['token'] ?? '');
if (!is_string($token)) oidcError('invalid_request');
$lookup = $pdo->prepare("SELECT a.client_id,a.scopes,c.scopes allowed,u.uuid,u.display_name,u.username,u.email,u.phone,
    UNIX_TIMESTAMP(t.expires_at) exp FROM user_tokens t JOIN sso_access a ON a.token_id=t.id
    JOIN sso_services c ON c.client_id=a.client_id JOIN users u ON u.id=t.user_id
    WHERE t.token=? AND t.expires_at>NOW() AND c.enabled=1 AND u.status='active' AND FIND_IN_SET('openid',a.scopes)");
$lookup->execute([coreTokenDigest($token)]);
$row = $lookup->fetch();
if ($action==='userinfo') {
    if (!$row) oidcError('invalid_token',401);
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
