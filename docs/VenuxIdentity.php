<?php
declare(strict_types=1);

/** Backend adapter for a first-party site. Start a protected PHP session before use. */
final class VenuxIdentity
{
    private const CORE = 'https://core.venuxserver.com';

    public function __construct(
        private string $client,
        private string $callback,
        private string $secret
    ) {
        if (session_status() !== PHP_SESSION_ACTIVE || !preg_match('/^[a-f0-9]{64}$/D', $secret)) {
            throw new LogicException('Missing PHP session or service key');
        }
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
    }

    private function request(string $action, array $data, string $authorization): array
    {
        $curl = curl_init(self::CORE.'/api/auth.php?action='.$action);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $action === 'sms_request' ? 25 : 12,
            CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Authorization: '.$authorization, 'Content-Type: application/json'],
        ]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($raw === false || !in_array($status, [200,201,400,401,403], true)) {
            throw new RuntimeException('Identity service unavailable');
        }
        $result = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_bool($result['success'] ?? null) || ($status < 300) !== $result['success']) {
            throw new RuntimeException('Unexpected identity response');
        }
        return $result;
    }

    private function service(): string
    {
        return 'Service '.$this->client.':'.$this->secret;
    }

    public function start(): never
    {
        $state = bin2hex(random_bytes(24));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['vn_flow'] = compact('state','verifier') + ['expires'=>time()+300];
        $challenge = rtrim(strtr(base64_encode(hash('sha256',$verifier,true)), '+/', '-_'), '=');
        header('Location: '.self::CORE.'/sso_session.php?'.http_build_query([
            'prompt'=>'none','redirect_uri'=>$this->callback,'state'=>$state,'code_challenge'=>$challenge,
        ]), true, 303);
        exit;
    }

    public function callback(array $query): string
    {
        $flow = $_SESSION['vn_flow'] ?? [];
        if (($flow['expires'] ?? 0)<time() || !is_string($query['state'] ?? null)
            || !hash_equals($flow['state'],$query['state'])) {
            throw new DomainException('Expired or mismatched login flow');
        }
        unset($_SESSION['vn_flow']);
        if (isset($flow['pending'])) {
            if (($query['session'] ?? '') !== 'created') return 'handoff_failed';
            return $this->accept($flow['pending']);
        }
        if (($query['error'] ?? '') === 'login_required') {
            $binding = $query['browser_challenge'] ?? '';
            if (!is_string($binding) || !preg_match('/^[a-f0-9]{64}$/D',$binding)) {
                throw new LogicException('Enable browser handoff for this service');
            }
            $_SESSION['vn_binding'] = ['value'=>$binding,'expires'=>time()+600];
            return 'guest';
        }
        if (!is_string($query['code'] ?? null)) throw new RuntimeException('SSO check failed');
        $reply = $this->request('exchange_code', [
            'client_id'=>$this->client, 'code'=>$query['code'], 'redirect_uri'=>$this->callback,
            'code_verifier'=>$flow['verifier'],
        ], $this->service());
        if (!$reply['success']) return 'exchange_failed';
        return $this->accept($reply['token_data']['token']);
    }

    private function accept(string $token): string
    {
        $account = $this->request('verify_token', [], 'Bearer '.$token);
        if (!$account['success'] || ($account['client_id'] ?? null) !== $this->client) {
            throw new DomainException('Session rejected');
        }
        session_regenerate_id(true);
        $_SESSION['vn_token'] = $token;
        unset($_SESSION['vn_binding']);
        return 'authenticated';
    }

    public function requestSms(string $phone): array
    {
        if (($_SESSION['vn_binding']['expires'] ?? 0)<time()) return ['error'=>'restart'];
        $pending = $_SESSION['vn_sms'] ?? [];
        if (($pending['retry'] ?? 0)>time()) return ['retry_after'=>$pending['retry']-time()];
        $result = $this->request('sms_request', ['phone'=>$phone], $this->service());
        if (!$result['success']) return ['error'=>'rejected','message'=>$result['message']];
        $_SESSION['vn_sms'] = [
            'id'=>$result['request_id'],'expires'=>time()+$result['expires_in'],
            'retry'=>time()+$result['retry_after'],
        ];
        return ['retry_after'=>$result['retry_after']];
    }

    /** Call only after checking the site's CSRF token. Return only safe fields to the view. */
    public function submit(string $action, array $form): array
    {
        if (!in_array($action, ['login','register','sms_verify'],true)) throw new InvalidArgumentException();
        $binding = $_SESSION['vn_binding'] ?? [];
        if (($binding['expires'] ?? 0)<time()) return ['error'=>'restart'];
        $state = bin2hex(random_bytes(24));
        $input = array_intersect_key($form, array_flip(['identifier','username','password','otp','email','phone','display_name']));
        if ($action === 'sms_verify') {
            $sms = $_SESSION['vn_sms'] ?? [];
            if (($sms['expires'] ?? 0)<time()) return ['error'=>'expired'];
            $input = ['request_id'=>$sms['id'],'code'=>$form['code'] ?? '','otp'=>$form['otp'] ?? ''];
        }
        $input['browser_handoff'] = [
            'redirect_uri'=>$this->callback, 'state'=>$state, 'browser_challenge'=>$binding['value'],
        ];
        $result = $this->request($action, $input, $this->service());
        if (!$result['success']) return ['error'=>$result['error_code'] ?? 'rejected','message'=>$result['message']];
        unset($_SESSION['vn_sms']);
        if (!isset($result['browser_handoff']['code'])) return ['error'=>'handoff_failed'];
        $_SESSION['vn_flow'] = ['state'=>$state,'pending'=>$result['token_data']['token'],'expires'=>time()+90];
        header('Referrer-Policy: origin');
        return ['url'=>self::CORE.'/sso_session.php','fields'=>[
            'handoff_code'=>$result['browser_handoff']['code'],'redirect_uri'=>$this->callback,'state'=>$state,
        ]];
    }

    public function user(): ?array
    {
        if (empty($_SESSION['vn_token'])) return null;
        $result = $this->request('verify_token', [], 'Bearer '.$_SESSION['vn_token']);
        if (!$result['success'] || ($result['client_id'] ?? null) !== $this->client) {
            unset($_SESSION['vn_token']);
            return null;
        }
        return $result['user'];
    }

    public function logout(): bool
    {
        if (empty($_SESSION['vn_token'])) throw new DomainException('No local credential');
        $result = $this->request('logout', [], 'Bearer '.$_SESSION['vn_token']);
        if (!$result['success']) throw new RuntimeException('Logout not confirmed');
        unset($_SESSION['vn_token'],$_SESSION['vn_flow'],$_SESSION['vn_binding'],$_SESSION['vn_sms']);
        session_regenerate_id(true);
        return $result['revoked'];
    }
}
