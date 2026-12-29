const { spawn, spawnSync } = require('node:child_process');
const { randomBytes, generateKeyPairSync } = require('node:crypto');
const { once } = require('node:events');
const { copyFileSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } = require('node:fs');
const net = require('node:net');
const { tmpdir } = require('node:os');
const { dirname, join, resolve } = require('node:path');

const root = resolve(__dirname, '..');
const php = process.env.PHP_BINARY || 'php';
const phpArgs = process.env.VENUX_TEST_PHP_INI ? ['-c', process.env.VENUX_TEST_PHP_INI] : [];
const suffix = randomBytes(8).toString('hex');
const env = {
    ...process.env,
    DB_HOST: process.env.DB_HOST || '127.0.0.1',
    DB_PORT: process.env.DB_PORT || '3306',
    DB_USER: process.env.DB_USER || 'root',
    DB_NAME: 'venux_test_core_' + suffix,
    VENUX_TEST_UPGRADE_DB: 'venux_test_legacy_' + suffix,
    VENUX_TEST_WEB_DB: 'venux_test_web_' + suffix,
    WEB_SMS_CAPTURE: join(tmpdir(), 'venux-suite-sms-'+suffix),
    WEB_TEST_PASSWORD: randomBytes(18).toString('hex'),
    WEB_TEST_SERVICE_KEY: randomBytes(32).toString('hex'),
    VENUX_TRUSTED_PROXIES: '',
    VENUX_CORE_ALLOW_NEWER_SCHEMA: '',
};
const scratch = mkdtempSync(join(tmpdir(), 'venux-suite-'));
const sandbox = join(scratch, 'site');
const signingKey = join(scratch, 'oidc.pem');
const webEnv = { ...env, DB_NAME: env.VENUX_TEST_WEB_DB, VENUX_OIDC_KEY_FILE: signingKey };

function run(command, args, options = {}) {
    const result = spawnSync(command, args, { cwd: sandbox, env, stdio: 'inherit', ...options });
    if (result.error) throw result.error;
    if (result.status !== 0) throw new Error(command + ' failed (' + (result.signal || result.status) + ')');
    return result.stdout;
}

function testDatabases(operation) {
    run(php, [...phpArgs, '-r', `
        require 'config/database.php';
        $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, '', DB_USER, DB_PASS);
        $created = [];
        try {
            foreach (array_slice($argv, 2) as $name) {
                if (!preg_match('/^venux_test_(core|legacy|web)_[a-f0-9]{16}$/D', $name)) {
                    throw new InvalidArgumentException('Invalid test database name');
                }
                if ($argv[1] === 'create') {
                    $pdo->exec('CREATE DATABASE ' . $name);
                    $created[] = $name;
                } else {
                    $pdo->exec('DROP DATABASE IF EXISTS ' . $name);
                }
            }
        } catch (Throwable $e) {
            foreach ($created as $name) $pdo->exec('DROP DATABASE ' . $name);
            throw $e;
        }
    `, operation, env.DB_NAME, env.VENUX_TEST_UPGRADE_DB, env.VENUX_TEST_WEB_DB]);
}

async function browserChecks() {
    const address = '127.0.0.1';
    const listener = net.createServer().listen(0, address);
    await once(listener, 'listening');
    const port = listener.address().port;
    await new Promise(resolve => listener.close(resolve));

    const server = spawn(php, [...phpArgs, '-d', 'display_errors=1', '-d', 'error_reporting=-1',
        '-d', 'session.save_path=' + scratch, '-S', address + ':' + port, 'tests/web_fixture.php'], {
        cwd: sandbox, env: webEnv, stdio: ['ignore', 'ignore', 'pipe'],
    });
    let serverLog = '';
    let ready;
    const started = new Promise(resolve => { ready = resolve; });
    server.stderr.on('data', chunk => {
        serverLog += chunk.toString();
        if (serverLog.includes('Development Server (http://' + address + ':' + port + ') started')) ready();
    });
    const closed = once(server, 'close');
    try {
        await Promise.race([started, closed.then(() => { throw new Error('PHP test server exited before starting'); })]);
        const browser = spawn(process.execPath, [join(__dirname, 'browser.cjs')], {
            cwd: sandbox, env: { ...env, WEB_TEST_URL: 'http://' + address + ':' + port + '/' }, stdio: 'inherit',
        });
        const [status] = await once(browser, 'close');
        if (status !== 0) throw new Error('Browser checks failed');
    } catch (error) {
        console.error(serverLog.trimEnd());
        throw error;
    } finally {
        server.kill();
        await closed;
    }
}

async function main() {
    let databasesCreated = false;
    try {
        const files = run('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'] })
            .split('\0').filter(Boolean);
        for (const file of files) {
            const target = join(sandbox, file);
            mkdirSync(dirname(target), { recursive: true });
            copyFileSync(join(root, file), target);
        }

        console.log('Checking PHP syntax');
        for (const file of files.filter(file => file.endsWith('.php'))) {
            run(php, [...phpArgs, '-l', file], { stdio: ['ignore', 'pipe', 'inherit'] });
        }
        console.log('Checking JavaScript syntax');
        for (const file of files.filter(file => /\.(cjs|js)$/.test(file))) {
            run(process.execPath, ['--check', file]);
        }
        console.log('Building CSS');
        run(process.execPath, [require.resolve('tailwindcss/lib/cli.js'), '-c', 'tailwind.config.cjs',
            '-i', 'assets/css/tailwind.input.css', '-o', 'assets/css/tailwind.css', '--minify']);

        testDatabases('create');
        databasesCreated = true;
        run(php, [...phpArgs, 'tests/database.php']);
        run(php, [...phpArgs, 'scripts/migrate.php', 'check']);
        // Simulate retrying the additive release after a partially recorded migration.
        run(php, [...phpArgs, '-r', `
            require 'config/database.php';
            getDBConnection()->exec("DELETE FROM schema_migrations WHERE version IN ('20261224_sso.sql','20261225_sms_login.sql','20261226_direct_checkout.sql','20261227_system_master_key.sql','20261229_file_sso_sms.sql')");
        `]);
        run(php, [...phpArgs, 'scripts/migrate.php', 'deploy-sso']);

        writeFileSync(join(sandbox, 'config', 'integrations.local.php'), `<?php
            return ['testshop' => [
                'key_hash' => hash('sha256', getenv('WEB_TEST_SERVICE_KEY')),
                'permissions' => ['invoices.create', 'invoices.read', 'invoices.list', 'wallet.topup', 'wallet.deposit',
                    'wallet.withdraw', 'wallet.transaction_status', 'wallet.transactions', 'sms.send', 'sms.credit', 'sms.status'],
                'payment_callbacks' => ['https://shop.example.test/payment'],
            ], 'vnserver' => [
                'key_hash' => hash('sha256', getenv('WEB_TEST_SERVICE_KEY')),
                'permissions' => ['sso.exchange'],
                'sso_pkce' => true,
                'sso_callbacks' => ['https://venuxserver.com/auth/callback'],
            ], 'reader' => [
                'key_hash' => hash('sha256', getenv('WEB_TEST_SERVICE_KEY')),
                'permissions' => ['wallet.balance'],
            ], 'creditonly' => [
                'key_hash' => hash('sha256', getenv('WEB_TEST_SERVICE_KEY')),
                'permissions' => ['wallet.deposit'],
            ], 'othershop' => [
                'key_hash' => hash('sha256', getenv('WEB_TEST_SERVICE_KEY')),
                'permissions' => ['invoices.read', 'invoices.list', 'wallet.transaction_status', 'wallet.transactions'],
            ]];
        `);
        const { privateKey } = generateKeyPairSync('rsa', {modulusLength:2048});
        writeFileSync(signingKey, privateKey.export({type:'pkcs8',format:'pem'}));
        await browserChecks();
        run(php, [...phpArgs, '-r', `
            require 'config/database.php';
            require 'includes/system_keys.php';
            $pdo = getDBConnection();
            $codes = $pdo->query("SELECT DISTINCT response_code FROM core_system_audit")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array(200, $codes) || !in_array(403, $codes)) throw new RuntimeException('Missing system audit events');
            $active = $pdo->query("SELECT expires_at,scopes FROM core_system_keys WHERE active_master=1")->fetchAll();
            if ($active !== [['expires_at'=>null, 'scopes'=>null]]) throw new RuntimeException('Expected one permanent full master key');
            $stmt = $pdo->prepare("UPDATE core_system_keys SET digest=?, revoked_at=NOW() WHERE active_master=1");
            $key = 'vns_' . bin2hex(random_bytes(32));
            $stmt->execute([hash('sha256', $key)]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Unexpected number of unrevoked keys');
            $_SERVER['HTTP_AUTHORIZATION'] = 'System ' . $key;
            register_shutdown_function(static function () {
                if (http_response_code() !== 401) throw new RuntimeException('Revoked key accepted');
            });
            authorizeSystemRequest($pdo, 'invoices.list', 1);
        `], {env: webEnv, stdio: ['ignore', 'pipe', 'inherit']});
        console.log('Checking the operations worker');
        run(php, [...phpArgs, '-d', 'auto_prepend_file=tests/web_fixture.php', 'scripts/process_operations.php'], { env: webEnv });
        run(php, [...phpArgs, '-r', `
            require 'config/database.php';
            $run = getDBConnection()->query('SELECT outcome FROM core_operation_runs ORDER BY id DESC LIMIT 1')->fetchColumn();
            if ($run !== 'ok') throw new RuntimeException('The operations worker did not record a successful run.');
        `], { env: webEnv });
        console.log('All Core checks passed');
    } finally {
        try {
            if (databasesCreated) testDatabases('drop');
        } finally {
            rmSync(env.WEB_SMS_CAPTURE, {force:true});
            rmSync(scratch, { recursive: true, force: true });
        }
    }
}

main().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
});
