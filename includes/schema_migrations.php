<?php

function coreReleaseId(): string
{
    $file = dirname(__DIR__) . '/config/release.php';
    return is_file($file) ? (require $file)['commit'] : 'local';
}

function coreSchemaFiles(): array
{
    $root = dirname(__DIR__);
    return array_merge([$root . '/database.sql'], glob($root . '/migrations/[0-9]*.sql'));
}

function corePendingMigrations(PDO $pdo, bool $allowNewer = false): array
{
    $files = [];
    foreach (coreSchemaFiles() as $path) {
        $files[basename($path)] = $path;
    }
    $manifest = dirname(__DIR__) . '/config/release.php';
    $checksums = [];
    if (is_file($manifest)) {
        $checksums = (require $manifest)['checksums'];
        $files = $checksums;
    }
    $table = $pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'schema_migrations'")->fetchColumn();
    if (!$table) {
        return $files;
    }

    $versions = array_filter(array_keys($files), static fn(string $name): bool => $name !== 'database.sql');
    $latest = $versions ? max($versions) : 'database.sql';
    foreach ($pdo->query('SELECT version, checksum FROM schema_migrations') as $row) {
        $version = $row['version'];
        if ($allowNewer && preg_match('/^[0-9]{8}_[a-z0-9_]+\.sql$/D', $version)
            && $latest !== 'database.sql' && strcmp($version, $latest) > 0) {
            continue;
        }
        if (!isset($files[$version]) || !hash_equals($row['checksum'], ($checksums[$version] ?? coreSchemaChecksum(file_get_contents($files[$version]))))) {
            throw new RuntimeException("Schema migration differs from this release: {$version}");
        }
        unset($files[$version]);
    }
    return $files;
}

function coreSchemaChecksum(string $sql): string
{
    return hash('sha256', str_replace("\r\n", "\n", $sql));
}

function applyCoreMigrations(PDO $pdo): void
{
    if (is_file(dirname(__DIR__) . '/config/release.php')) throw new RuntimeException('Apply migrations from checkout only.');
    $lockName = hash('sha256', 'venux-schema:' . $pdo->query('SELECT DATABASE()')->fetchColumn());
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Another schema migration is in progress.');
    }

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(191) PRIMARY KEY,
            checksum CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB');
        $record = $pdo->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)');
        foreach (corePendingMigrations($pdo) as $version => $file) {
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read migration: {$version}");
            }
            $statements = explode(';', preg_replace('/^--[^\r\n]*$/m', '', $sql));
            foreach ($statements as $index => $statement) {
                if (trim($statement) === '') {
                    continue;
                }
                try {
                    $pdo->exec($statement);
                } catch (PDOException $e) {
                    throw new RuntimeException("Migration {$version}, statement " . ($index + 1), 0, $e);
                }
            }
            $record->execute([$version, coreSchemaChecksum($sql)]);
        }
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}
