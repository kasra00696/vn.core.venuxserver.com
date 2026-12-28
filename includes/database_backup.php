<?php

if (!defined('VENUX_CORE')) {
    exit;
}

class CoreBackupException extends RuntimeException {}

const CORE_BACKUP_ROW_LIMIT = 16 * 1024 * 1024;

function coreBackupIdentifier(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function coreBackupSchema(PDO $pdo): array
{
    $tables = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$tables || array_diff($tables, ['InnoDB'])) {
        throw new CoreBackupException('پشتیبان‌گیری و بازیابی به جدول‌های InnoDB نیاز دارد.');
    }

    $columns = array_fill_keys(array_keys($tables), []);
    $metadata = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE,
        COLLATION_NAME, EXTRA, GENERATION_EXPRESSION FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() ORDER BY ORDINAL_POSITION");
    foreach ($metadata->fetchAll(PDO::FETCH_NUM) as [$table, $column, $type, $nullable, $collation, $extra, $expression]) {
        if (isset($columns[$table])) {
            $columns[$table][$column] = [$type, $nullable, $collation, $extra, (string)$expression];
        }
    }

    $dependencies = array_fill_keys(array_keys($tables), []);
    $references = $pdo->query("SELECT DISTINCT TABLE_NAME, REFERENCED_TABLE_NAME, REFERENCED_TABLE_SCHEMA
        FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL");
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    foreach ($references->fetchAll(PDO::FETCH_NUM) as [$table, $parent, $schema]) {
        if ($schema !== $database || !isset($tables[$parent])) {
            throw new CoreBackupException('پشتیبان‌گیری از جدول‌های وابسته به پایگاه دادهٔ دیگر پشتیبانی نمی‌شود.');
        }
        $dependencies[$table][] = $parent;
    }

    ksort($columns, SORT_STRING);
    $ordered = [];
    while ($columns) {
        $previousCount = count($columns);
        foreach ($columns as $table => $fields) {
            if (!array_diff($dependencies[$table], array_keys($ordered))) {
                $ordered[$table] = $fields;
                unset($columns[$table]);
            }
        }
        if (count($columns) === $previousCount) {
            throw new CoreBackupException('وابستگی حلقوی جدول‌ها برای بازیابی پشتیبانی نمی‌شود.');
        }
    }
    return $ordered;
}

function coreBackupColumns(array $fields): string
{
    $writable = array_filter($fields, static fn(array $field): bool => $field[4] === '');
    return implode(', ', array_map('coreBackupIdentifier', array_keys($writable)));
}

function coreBackupWrite($stream, array $record): void
{
    $line = json_encode($record, JSON_THROW_ON_ERROR) . "\n";
    if (strlen($line) > CORE_BACKUP_ROW_LIMIT) {
        throw new CoreBackupException('اندازهٔ یکی از رکوردهای فایل پشتیبان بیش از ۱۶ مگابایت است.');
    }
    if (fwrite($stream, $line) !== strlen($line)) {
        throw new CoreBackupException('فضای موقت برای ساخت فایل پشتیبان کافی نیست.');
    }
}

function coreBackupRead($stream): ?array
{
    $line = fgets($stream, CORE_BACKUP_ROW_LIMIT + 1);
    if ($line === false && feof($stream)) {
        return null;
    }
    $record = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true) : null;
    if (!is_array($record) || !array_is_list($record)) {
        throw new CoreBackupException('فایل پشتیبان نامعتبر، ناقص یا دارای رکورد بزرگ‌تر از حد مجاز است.');
    }
    return $record;
}

function coreBackupConnection(): PDO
{
    $pdo = connectCoreDatabase(DB_HOST, (string)DB_PORT, DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO'");
    $pdo->exec('SET SESSION foreign_key_checks = 1');
    return $pdo;
}

function coreBackupExport(PDO $pdo, $stream): void
{
    $schema = coreBackupSchema($pdo);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    try {
        coreBackupWrite($stream, ['venux-core-backup', 1, $schema]);
        $bufferedQuery = PHP_VERSION_ID >= 80400
            ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
            : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        $pdo->setAttribute($bufferedQuery, false);
        $count = 0;
        foreach ($schema as $table => $fields) {
            $columns = coreBackupColumns($fields);
            $result = $pdo->query("SELECT {$columns} FROM " . coreBackupIdentifier($table));
            try {
                while (($row = $result->fetch(PDO::FETCH_NUM)) !== false) {
                    $values = array_map(static fn($value) => $value === null ? null : base64_encode((string)$value), $row);
                    coreBackupWrite($stream, [$table, $values]);
                    $count++;
                }
            } finally {
                $result->closeCursor();
            }
        }
        coreBackupWrite($stream, ['end', $count]);
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function coreBackupRestore(PDO $pdo, $stream): void
{
    $schema = coreBackupSchema($pdo);
    if (coreBackupRead($stream) !== ['venux-core-backup', 1, $schema]) {
        throw new CoreBackupException('ساختار فایل پشتیبان با جدول‌ها و ستون‌های این پایگاه داده هم‌خوانی ندارد.');
    }

    $lockName = hash('sha256', 'venux-restore:' . $pdo->query('SELECT DATABASE()')->fetchColumn());
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    $acquired = (int)$lock->fetchColumn() === 1;
    $lock->closeCursor();
    if (!$acquired) {
        throw new CoreBackupException('بازیابی دیگری در حال اجرا است.');
    }
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        foreach (array_reverse(array_keys($schema)) as $table) {
            $pdo->exec('DELETE FROM ' . coreBackupIdentifier($table));
        }
        $inserts = [];
        $positions = array_flip(array_keys($schema));
        $position = 0;
        $count = 0;
        while (($record = coreBackupRead($stream)) !== ['end', $count]) {
            if (count($record ?? []) !== 2 || !is_string($record[0]) || !isset($positions[$record[0]])
                || $positions[$record[0]] < $position || !is_array($record[1]) || !array_is_list($record[1])) {
                throw new CoreBackupException('ترتیب یا قالب رکوردهای فایل پشتیبان نامعتبر است.');
            }
            [$table, $values] = $record;
            $position = $positions[$table];
            $fieldCount = count(array_filter($schema[$table], static fn(array $field): bool => $field[4] === ''));
            if (count($values) !== $fieldCount) {
                throw new CoreBackupException('تعداد ستون‌های یکی از رکوردهای فایل پشتیبان نامعتبر است.');
            }
            foreach ($values as &$value) {
                if ($value !== null) {
                    $value = is_string($value) ? base64_decode($value, true) : false;
                    if ($value === false) {
                        throw new CoreBackupException('مقدار یکی از رکوردهای فایل پشتیبان نامعتبر است.');
                    }
                }
            }
            unset($value);
            if (!isset($inserts[$table])) {
                $columns = coreBackupColumns($schema[$table]);
                $placeholders = implode(', ', array_fill(0, $fieldCount, '?'));
                $inserts[$table] = $pdo->prepare('INSERT INTO ' . coreBackupIdentifier($table)
                    . " ({$columns}) VALUES ({$placeholders})");
            }
            $inserts[$table]->execute($values);
            $count++;
        }
        if (coreBackupRead($stream) !== null) {
            throw new CoreBackupException('پس از پایان فایل پشتیبان دادهٔ اضافی وجود دارد.');
        }
        if (!$pdo->query("SELECT 1 FROM admins WHERE role = 'super_admin' AND status = 'active' LIMIT 1")->fetchColumn()) {
            throw new CoreBackupException('فایل پشتیبان باید دست‌کم یک حساب فعال مدیر کل داشته باشد.');
        }
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
    }
}
