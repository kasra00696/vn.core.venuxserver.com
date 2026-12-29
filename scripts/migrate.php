<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!defined('VENUX_CORE')) define('VENUX_CORE',true);

$command = $argv[1] ?? '';
if (!in_array($command, ['apply', 'check', 'deploy-sso'], true)) {
    fwrite(STDERR, "Usage: php scripts/migrate.php apply|check|deploy-sso [installed-credentials.php]\n");
    exit(2);
}

try {
    if (isset($argv[2])) {
        if (!is_file($argv[2]) || !is_readable($argv[2])) {
            throw new RuntimeException('Cannot read the installed database credentials file.');
        }
        require_once $argv[2];
    }
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/../includes/schema_migrations.php';
    if (DB_NAME === '' || DB_USER === '') {
        throw new RuntimeException('Database credentials are missing.');
    }
    $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, DB_NAME, DB_USER, DB_PASS);
    if ($command === 'deploy-sso') {
        $pending = array_keys(corePendingMigrations($pdo));
        if ($pending && !array_diff($pending, ['20261224_sso.sql','20261225_sms_login.sql','20261226_direct_checkout.sql',
            '20261227_system_master_key.sql','20261229_file_sso_sms.sql'])) {
            applyCoreMigrations($pdo);
        }
    }
    if ($command === 'apply') {
        applyCoreMigrations($pdo);
    }
    $allowNewer = $command === 'check' && getenv('VENUX_CORE_ALLOW_NEWER_SCHEMA') === '1';
    $pending = corePendingMigrations($pdo, $allowNewer);
    if ($pending) {
        fwrite(STDERR, 'Pending schema migrations: ' . implode(', ', array_keys($pending)) . PHP_EOL);
        exit(1);
    }
    fwrite(STDOUT, "Database schema matches this release.\n");
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    if ($e->getPrevious()) {
        fwrite(STDERR, $e->getPrevious()->getMessage() . PHP_EOL);
    }
    exit(1);
}
