<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if ($argc !== 3 || $argv[2] !== '--replace') {
    fwrite(STDERR, "Usage: php scripts/restore_database.php /private/path/backup.jsonl --replace\n");
    exit(1);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/database_backup.php';

$stream = is_file($argv[1]) ? @fopen($argv[1], 'rb') : false;
if ($stream === false) {
    fwrite(STDERR, "Cannot read the backup file.\n");
    exit(1);
}
try {
    coreBackupRestore(coreBackupConnection(), $stream);
    fwrite(STDOUT, "Database restored successfully.\n");
} catch (CoreBackupException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Database restore failed (' . get_class($e) . ', ' . $e->getCode() . ').' . PHP_EOL);
    exit(1);
} finally {
    fclose($stream);
}
