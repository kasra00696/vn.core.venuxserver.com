<?php
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || !preg_match('/^venux_test_web_[a-f0-9]{16}$/D', getenv('DB_NAME') ?: '')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/external_transport.php';
CoreExternalTransport::useTestAdapters(
    static function (string $url, array $options): array {
        $path = parse_url($url, PHP_URL_PATH);
        if (str_ends_with($path, '/verify/lookup.json')) {
            parse_str($options[CURLOPT_POSTFIELDS] ?? '', $payload);
            if (in_array($payload['receptor'], ['09121112233', getenv('VENUX_TEST_SMS_PHONE') ?: '09121112234'], true)
                && $payload['template']==='VenuxMobileVerify'
                && preg_match('/^[0-9]{6}$/D',$payload['token'])) {
                file_put_contents(getenv('WEB_SMS_CAPTURE'),$payload['token']);
            } elseif ($payload !== ['receptor' => '09123456789', 'token' => '123456', 'template' => 'fixtureverify']
                && $payload !== ['receptor' => '09123456789', 'token' => '123456', 'template' => 'VenuxMobileVerify']
                && $payload !== ['receptor' => '09123456789', 'token' => '012345', 'template' => 'VenuxMobileVerify']
                && $payload !== ['receptor' => '09123456789', 'token' => '654321', 'template' => 'fixtureverify',
                    'token2' => '0', 'token3' => '0']) {
                throw new RuntimeException('Unexpected verification SMS parameters');
            }
            return ['{"return":{"status":200},"entries":[{"messageid":12346}]}', '', 200];
        }
        if (str_ends_with($path, '/sms/status.json') && parse_url($url, PHP_URL_QUERY) === 'messageid=12346') {
            return ['{"return":{"status":200},"entries":[{"messageid":12346,"status":10}]}', '', 200];
        }
        $response = match (true) {
            str_ends_with($path, '/request.json') => ['data' => ['code' => 100, 'authority' =>
                substr(hash('sha256', $options[CURLOPT_POSTFIELDS]), 0, 36)]],
            str_ends_with($path, '/verify.json') => ['data' => ['code' => 100, 'ref_id' => 123456]],
            str_ends_with($path, '/sms/send.json'), str_ends_with($path, '/sms/status.json') => [
                'return' => ['status' => 200], 'entries' => [['messageid' => 12345, 'status' => 5]],
            ],
            str_ends_with($path, '/account/info.json') => [
                'return' => ['status' => 200], 'entries' => ['remaincredit' => 1000000],
            ],
            default => throw new RuntimeException('Unexpected fixture HTTP request to ' . $path),
        };
        return [json_encode($response, JSON_THROW_ON_ERROR), '', 200];
    },
    static fn (): array => ['success' => true],
);
return false;
