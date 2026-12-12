<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/schema_migrations.php';
require_once __DIR__ . '/../includes/wallet_adjustment.php';
require_once __DIR__ . '/../includes/invoice_creation.php';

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
applyCoreMigrations($upgrade);
expect(corePendingMigrations($upgrade) === [], 'Legacy schema did not migrate.');
expect((int)$upgrade->query('SELECT balance_irr FROM wallets WHERE user_id = 1')->fetchColumn() === 12345, 'Upgrade changed the legacy wallet.');

$input = ['username' => 'person', 'display_name' => 'Person', 'email' => 'person@example.test', 'password' => 'Test-passphrase-9!'];
$registered = attemptClientRegister($fresh, $input, issueToken: false);
expect($registered['success'] && (int)$registered['user']['id'] === 1, 'Could not register the test user.');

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

echo "Fresh and legacy schemas, concurrent adjustments, and invoice issuance and settlement passed.\n";
