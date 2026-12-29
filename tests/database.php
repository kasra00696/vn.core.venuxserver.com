<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/schema_migrations.php';
require_once __DIR__ . '/../includes/wallet_adjustment.php';
require_once __DIR__ . '/../includes/invoice_creation.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../modules/password_reset/service.php';
require_once __DIR__ . '/../modules/sms_kavenegar/service.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function testDatabase(string $name): PDO
{
    expect(str_starts_with($name, 'venux_test_'), 'Use a disposable venux_test_* database.');
    return connectCoreDatabase(DB_HOST, (string)DB_PORT, $name, DB_USER, DB_PASS);
}

$fresh = testDatabase(DB_NAME);
if (($argv[1] ?? '') === '--withdraw') {
    echo json_encode(coreWalletTransfer($fresh, 'test', 'withdraw', 1, 300000, $argv[2], 'race'), JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === '--adjust') {
    echo json_encode(adjustWalletBalance($fresh, ['id' => 1, 'username' => 'operator'], 1, 10000, 'Test', $argv[2], 0), JSON_THROW_ON_ERROR);
    exit;
}

$upgrade = testDatabase(getenv('VENUX_TEST_UPGRADE_DB') ?: '');
foreach ([$fresh, $upgrade] as $db) {
    expect(!$db->query('SHOW TABLES')->fetch(), 'The test databases must be empty.');
}

expect(count(corePendingMigrations($fresh)) === count(coreSchemaFiles()), 'Fresh schema should report pending migrations.');
applyCoreMigrations($fresh);
expect(corePendingMigrations($fresh) === [], 'Fresh schema did not migrate.');
applyCoreMigrations($fresh);

foreach (array_slice(coreSchemaFiles(), 0, 3) as $path) {
    foreach (explode(';', preg_replace('/^--[^\r\n]*$/m', '', file_get_contents($path))) as $statement) {
        if (trim($statement) !== '') {
            $upgrade->exec($statement);
        }
    }
}
$upgrade->exec("INSERT INTO users (uuid, username, password_hash, display_name) VALUES (UUID(), 'legacy', 'fixture', 'Legacy')");
$upgrade->exec("INSERT INTO wallets (user_id, balance_irr) VALUES (1, 12345)");
$legacyToken = str_repeat('a', 64);
$upgrade->prepare("INSERT INTO user_tokens (user_id, token, token_type, expires_at) VALUES (1, ?, 'bearer', DATE_ADD(NOW(), INTERVAL 1 DAY))")
    ->execute([$legacyToken]);
$upgrade->exec('UPDATE wallets SET locked_balance_irr=100 WHERE user_id=1');
try {
    applyCoreMigrations($upgrade);
    throw new RuntimeException('Outstanding holds must block migration');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), '20261221_wallet_api.sql'), 'Unexpected migration failure: '.$error->getMessage());
}
$upgrade->exec('UPDATE wallets SET locked_balance_irr=0 WHERE user_id=1');
$systemKeySchema = file_get_contents(__DIR__ . '/../migrations/20261223_system_keys.sql');
foreach (explode(';', $systemKeySchema) as $statement) {
    if (trim($statement) !== '') $upgrade->exec($statement);
}
$upgrade->exec("INSERT INTO admins (id,username,email,password_hash,display_name) VALUES
    (1,'legacy-admin','legacy-admin@example.test','fixture','Legacy admin')");
$legacyMasterDigest = hash('sha256', 'fixture-master');
$legacySystemKey = $upgrade->prepare("INSERT INTO core_system_keys (owner_id,label,client_id,digest,scopes,expires_at)
    VALUES (1,?,?,?,?,NOW()+INTERVAL 1 DAY)");
$legacySystemKey->execute(['master','system.admin',$legacyMasterDigest,'["wallet.balance"]']);
$legacySystemKey->execute(['another','system.admin',hash('sha256', 'fixture-another'),'["invoices.list"]']);
$upgrade->exec("INSERT INTO core_system_audit (key_id,operation,response_code) VALUES (1,'wallet.balance',200)");

applyCoreMigrations($upgrade);
expect(activeCoreUserId($upgrade, $legacyToken) === 1, 'Existing token stopped working after migration.');
expect($upgrade->query('SELECT token FROM user_tokens')->fetchColumn() === coreTokenDigest($legacyToken), 'Legacy token was left in plaintext.');
expect(corePendingMigrations($upgrade) === [], 'Legacy schema did not migrate.');
expect((int)$upgrade->query('SELECT balance_irr FROM wallets WHERE user_id = 1')->fetchColumn() === 12345, 'Upgrade changed the legacy wallet.');
$masterRows = $upgrade->query('SELECT id,digest,scopes,expires_at FROM core_system_keys WHERE active_master=1')->fetchAll();
expect($masterRows === [['id'=>1,'digest'=>$legacyMasterDigest,'scopes'=>'["wallet.balance"]','expires_at'=>null]],
    'Upgrade did not retain the old master secret and its existing scopes.');
expect((int)$upgrade->query('SELECT COUNT(*) FROM core_system_keys WHERE revoked_at IS NOT NULL')->fetchColumn() === 1,
    'Upgrade left a second active key.');
expect((int)$upgrade->query('SELECT COUNT(*) FROM core_system_audit WHERE key_id=1')->fetchColumn() === 1,
    'Upgrade lost legacy key audit history.');
$upgrade->exec("DELETE FROM schema_migrations WHERE version='20261227_system_master_key.sql'");
applyCoreMigrations($upgrade);
expect($upgrade->query('SELECT id,digest,scopes,expires_at FROM core_system_keys WHERE active_master=1')->fetchAll() === $masterRows,
    'Retrying the migration changed the retained master.');

$input = ['username' => 'person', 'display_name' => 'Person', 'email' => 'person@example.test', 'password' => 'Test-passphrase-9!'];
$registered = attemptClientRegister($fresh, $input, issueToken: false);
expect($registered['success'] && (int)$registered['user']['id'] === 1, 'Could not register the test user.');
expect(corePhone('+۹۸ ۹۱۲ ۳۴۵ ۶۷۸۹') === '09123456789', 'Iranian phone digits did not normalize.');
expect(coreTotpSetupKey('foobar') === 'MZXW6YTBOI', 'Authenticator key encoding differs from Base32.');
expect(reserveCoreAttempt($fresh, 'test', 'same', 1, 600), 'First rate limit reservation failed.');
expect(!reserveCoreAttempt($fresh, 'test', 'same', 1, 600), 'Repeated reservation exceeded the rate limit.');
$login = attemptClientLogin($fresh, $input['username'], $input['password']);
expect($login['success'] && activeCoreUserId($fresh, $login['token_data']['token']) === 1, 'Could not authenticate with a hashed token.');
expect($fresh->query('SELECT token FROM user_tokens')->fetchColumn() === coreTokenDigest($login['token_data']['token']), 'New API token was stored in plaintext.');

putenv('VENUX_OTP_SECRET=local-core-database-test-secret');
$deliveryCode = '';
CoreExternalTransport::useTestAdapters(null, static function (string $recipient, string $subject, string $body) use (&$deliveryCode): array {
    expect($recipient === 'person@example.test', 'Recovery was not sent to the verified address.');
    preg_match('/[0-9]{6}/', $body, $matches);
    $deliveryCode = $matches[0];
    return ['success' => true];
});
$unknown = initiatePasswordReset($fresh, 'unknown', 'email', '192.0.2.10');
$unverified = initiatePasswordReset($fresh, $input['email'], 'email', '192.0.2.10');
expect($unknown['success'] && $unverified['success'] && $deliveryCode === ''
    && $unknown['masked_destination'] === $unverified['masked_destination'], 'Recovery revealed or contacted an unverified account.');
$fresh->exec('UPDATE users SET email_verified_at = NOW() WHERE id = 1');
$recovery = initiatePasswordReset($fresh, $input['email'], 'email', '192.0.2.10');
$lookup = $fresh->prepare('SELECT request_id FROM core_recovery_challenges WHERE public_id = ?');
$lookup->execute([$recovery['request_id']]);
$internalRequest = (int)$lookup->fetchColumn();
expect($deliveryCode !== '' && $internalRequest > 0 && $internalRequest !== $recovery['request_id'], 'Recovery ID was not opaque.');
$verified = verifyPasswordResetOtp($fresh, $internalRequest, $deliveryCode);
expect($verified['success'], 'A valid code to a verified contact was rejected.');
expect(completePasswordReset($fresh, $verified['reset_token'], 'Test-new-passphrase1!')['success'], 'Password reset failed.');
expect(activeCoreUserId($fresh, $login['token_data']['token']) === null, 'Password reset kept the old token active.');

// Hold the wallet so both workers overlap before either posts to the ledger.
$key = bin2hex(random_bytes(16));
$fresh->beginTransaction();
$fresh->query('SELECT id FROM wallets WHERE user_id = 1 FOR UPDATE')->fetchColumn();
$workers = [];
for ($i = 0; $i < 2; $i++) {
    $ini = php_ini_loaded_file();
    $command = $ini ? [PHP_BINARY, '-c', $ini] : [PHP_BINARY];
    $process = proc_open([...$command, __FILE__, '--adjust', $key], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process), 'Could not start an adjustment worker.');
    $workers[] = [$process, $pipes];
}
usleep(250000);
$fresh->commit();
$references = [];
foreach ($workers as [$process, $pipes]) {
    $result = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process) === 0, 'Adjustment worker failed: ' . $errors);
    $references[] = json_decode($result, true, flags: JSON_THROW_ON_ERROR)['ref'] ?? null;
}
expect($references[0] !== null && $references[0] === $references[1], 'Duplicate adjustments must share the same reference.');
expect((int)$fresh->query('SELECT COUNT(*) FROM wallet_transactions')->fetchColumn() === 1, 'Duplicate adjustments wrote multiple entries.');
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id = 1')->fetchColumn() === 10000, 'Balance should increase once.');
$operator = ['id' => 1, 'username' => 'operator'];
expect(adjustWalletBalance($fresh, $operator, 1, 20000, 'Changed amount', $key, 0)['err'] === 'adjustment_mismatch', 'Changed payload reused the same key.');
expect(adjustWalletBalance($fresh, $operator, 1, 10000, 'Stale review', str_repeat('a', 32), 0)['err'] === 'balance_changed', 'A stale balance was accepted.');
expect(adjustWalletBalance($fresh, $operator, 1, -20000, 'Overdraw', str_repeat('b', 32), 10000)['err'] === 'insufficient_funds', 'An overdraft was accepted.');

$fresh->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('zarinpal_merchant_id', 'test-merchant')
    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$requests = 0;
CoreExternalTransport::useTestAdapters(static function (string $url, array $options) use (&$requests): array {
    $payload = json_decode($options[CURLOPT_POSTFIELDS], true, flags: JSON_THROW_ON_ERROR);
    expect($payload['amount'] === 50000, 'The payment adapter changed the existing gateway amount.');
    if (str_ends_with($url, 'request.json')) {
        $requests++;
        $data = ['code' => 100, 'authority' => str_repeat('A', 36)];
    } else {
        expect(str_ends_with($url, 'verify.json') && $payload['authority'] === str_repeat('A', 36), 'Unexpected gateway operation.');
        $data = ['code' => 100, 'ref_id' => 123456];
    }
    return [json_encode(['data' => $data], JSON_THROW_ON_ERROR), '', 200];
});
VenuxModuleManager::init($fresh);
[$status, $issued] = issueInvoice($fresh, CORE_WALLET_CLIENT, 1, 500000, 'Wallet test', '', '', 'invoice-test', 'wallet_topup');
expect($status === 200, 'Could not issue the test invoice.');
[, $repeated] = issueInvoice($fresh, CORE_WALLET_CLIENT, 1, 500000, 'Wallet test', '', '', 'invoice-test', 'wallet_topup');
expect($repeated['invoice_num'] === $issued['invoice_num'] && $requests === 1, 'Duplicate issuance reached the gateway.');
$invoice = findInvoice($fresh, $issued['invoice_num']);
expect(verifyInvoicePayment($fresh, $invoice)['status'] === 'paid', 'Invoice did not settle.');
expect(verifyInvoicePayment($fresh, $invoice)['status'] === 'paid', 'Repeated settlement failed.');
expect((int)$fresh->query("SELECT COUNT(*) FROM wallet_transactions WHERE type = 'gateway_deposit'")->fetchColumn() === 1, 'Repeated settlement credited the ledger twice.');
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id = 1')->fetchColumn() === 510000, 'Incorrect balance after settlement.');

expect((int)$fresh->query('SELECT COUNT(*) FROM invoice_notification_jobs')->fetchColumn() === 1, 'Settlement did not queue exactly one notification.');
expect((int)$fresh->query("SELECT COUNT(*) FROM invoice_events WHERE event = 'settled'")->fetchColumn() === 1, 'Settlement did not leave exactly one event.');

$failedRequests = 0;
CoreExternalTransport::useTestAdapters(static function (string $url, array $options) use (&$failedRequests): array {
    expect(str_ends_with($url, 'request.json'), 'Unexpected operation during issuance retry.');
    return ++$failedRequests === 1 ? [false, 'fixture offline', 0]
        : ['{"data":{"code":100,"authority":"BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB"}}', '', 200];
});
[$failure] = issueInvoice($fresh, CORE_WALLET_CLIENT, 1, 500000, 'Retry test', '', '', 'invoice-retry', 'wallet_topup');
expect($failure === 502, 'Simulated outage did not return 502.');
$draft = $fresh->query("SELECT invoice_num FROM invoices WHERE authority IS NULL AND description = 'Retry test'")->fetchColumn();
[$recoveredStatus, $recovered] = issueInvoice($fresh, CORE_WALLET_CLIENT, 1, 500000, 'Retry test', '', '', 'invoice-retry', 'wallet_topup');
expect($recoveredStatus === 200 && $recovered['invoice_num'] === $draft && $failedRequests === 2, 'Retry did not resume the saved issuance request.');

$fresh->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('kavenegar_api_key', 'test-api-key')
    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
$fresh->exec("INSERT INTO sms_logs (receptor, message, kavenegar_message_id, status)
    VALUES ('09120000000', 'Test', '123456789', 'sent')");
CoreExternalTransport::useTestAdapters(static function (string $url, array $options): array {
    expect(str_contains($url, '/sms/status.json?messageid=123456789'), 'Unexpected delivery request.');
    return ['{"return":{"status":200},"entries":[{"messageid":123456789,"status":10}]}', '', 200];
});
refreshKavenegarDelivery($fresh);
expect($fresh->query("SELECT status FROM sms_logs WHERE kavenegar_message_id = '123456789'")->fetchColumn() === 'delivered',
    'Delivery history did not use the reported status.');
CoreExternalTransport::useTestAdapters(static fn (): array => ['{"return":{"status":200},"entries":[{"message":"OTP 123456"}]}', '', 200]);
$invalidLookup = sendKavenegarMobileVerification($fresh, '09120000000', '123456');
expect(!$invalidLookup['success'] && !str_contains($invalidLookup['message'], '123456'),
    'A lookup without a message ID must fail without exposing the OTP.');
$lookupLog = $fresh->prepare('SELECT status, error_message FROM sms_logs WHERE id=?');
$lookupLog->execute([$invalidLookup['log_id']]);
$invalidLookupLog = $lookupLog->fetch();
expect($invalidLookupLog['status'] === 'failed' && !str_contains($invalidLookupLog['error_message'], '123456'),
    'Malformed lookup response must be recorded without the OTP.');
require __DIR__ . '/identity.php';
require __DIR__ . '/contracts.php';
require __DIR__ . '/wallet.php';
require __DIR__ . '/operations.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/sso_reports.php';

$fresh->exec("INSERT INTO users (uuid, username, display_name, password_hash, phone)
    VALUES (UUID(), 'sms-recovery-fixture', 'SMS recovery fixture', 'fixture', '09127776655')");
$smsUserId = (int)$fresh->lastInsertId();
$smsRecoveryCode = '';
CoreExternalTransport::useTestAdapters(static function (string $url, array $options) use (&$smsRecoveryCode): array {
    parse_str($options[CURLOPT_POSTFIELDS], $fields);
    expect(str_ends_with($url, '/verify/lookup.json') && $fields['receptor'] === '09127776655',
        'Recovery must use the number stored on the account.');
    $smsRecoveryCode = $fields['token'];
    return ['{"return":{"status":200},"entries":[{"messageid":654321}]}', '', 200];
});
$smsRecovery = initiatePasswordReset($fresh, '09127776655', 'sms', '192.0.2.23');
$challenge = $fresh->prepare('SELECT request_id FROM core_recovery_challenges WHERE public_id = ?');
$challenge->execute([$smsRecovery['request_id']]);
$smsRecoveryId = (int)$challenge->fetchColumn();
expect($smsRecoveryId > 0 && $smsRecoveryCode !== '', 'Recovery must send an OTP without prior mobile verification.');
expect(!verifyPasswordResetOtp($fresh, $smsRecoveryId, '000000')['success'], 'Recovery must require the issued code.');
$smsProof = verifyPasswordResetOtp($fresh, $smsRecoveryId, $smsRecoveryCode);
expect(completePasswordReset($fresh, $smsProof['reset_token'], 'SMS-new-passphrase1!')['success'],
    'The SMS recovery code must allow password reset without prior mobile verification.');
$stored = $fresh->prepare('SELECT password_hash, phone_verified_at FROM users WHERE id = ?');
$stored->execute([$smsUserId]);
$accountAfterRecovery = $stored->fetch();
expect($accountAfterRecovery['phone_verified_at'] === null
    && password_verify('SMS-new-passphrase1!', $accountAfterRecovery['password_hash']),
    'SMS recovery must update the password independently of the verification flag.');
echo "Schema, login, TOTP, PKCE, recovery, adjustments, wallet transfers, settlement, reconciliation, queue and SMS passed.\n";
