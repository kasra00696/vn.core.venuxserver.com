<?php

if (!defined('VENUX_CORE')) {
    exit;
}

const CORE_BACKUP_UPLOAD_LIMIT = 512 * 1024 * 1024;
const CORE_BACKUP_CHUNK_LIMIT = 256 * 1024;
const CORE_BACKUP_UPLOAD_TTL = 3600;

function coreBackupDiscardUpload(): void
{
    $upload = $_SESSION['core_backup_upload'] ?? null;
    unset($_SESSION['core_backup_upload']);
    if ($upload && is_file($upload['path'])) {
        @unlink($upload['path']);
    }
}

function coreBackupHandleUpload(int $adminId, string $step): array
{
    $upload = $_SESSION['core_backup_upload'] ?? null;
    if ($upload && ($upload['admin'] !== $adminId || $upload['updated'] < time() - CORE_BACKUP_UPLOAD_TTL)) {
        coreBackupDiscardUpload();
        $upload = null;
    }

    if ($step === 'start') {
        if (($_POST['confirm_restore'] ?? '') !== '1') {
            throw new CoreBackupException('جایگزینی داده‌های فعلی را تأیید کنید.');
        }
        $size = filter_var($_POST['size'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => CORE_BACKUP_UPLOAD_LIMIT],
        ]);
        if ($size === false) {
            throw new CoreBackupException('فایل باید بزرگ‌تر از صفر و حداکثر ۵۱۲ مگابایت باشد.');
        }
        coreBackupDiscardUpload();
        $prefix = 'venux-backup-' . substr(hash('sha256', __DIR__), 0, 12) . '-';
        foreach (glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '*') ?: [] as $path) {
            $modified = @filemtime($path);
            if ($modified !== false && $modified < time() - CORE_BACKUP_UPLOAD_TTL && is_file($path)) {
                @unlink($path);
            }
        }
        $id = bin2hex(random_bytes(16));
        $path = @tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new CoreBackupException('سرور نتوانست فایل موقت بارگذاری را بسازد.');
        }
        $_SESSION['core_backup_upload'] = [
            'id' => $id,
            'admin' => $adminId,
            'path' => $path,
            'size' => $size,
            'offset' => 0,
            'updated' => time(),
        ];
        return ['id' => $id];
    }

    if (!$upload || ($_SERVER['HTTP_X_BACKUP_UPLOAD_ID'] ?? '') !== $upload['id']) {
        throw new CoreBackupException('بارگذاری فعال پیدا نشد. فایل را دوباره انتخاب و ارسال کنید.');
    }
    if ($step === 'abort') {
        coreBackupDiscardUpload();
        return [];
    }
    if ($step === 'chunk') {
        $offset = $_SERVER['HTTP_X_BACKUP_OFFSET'] ?? '';
        if ($offset !== (string)$upload['offset']) {
            throw new CoreBackupException('ترتیب دریافت بخش‌های فایل به هم خورده است.');
        }
        $data = file_get_contents('php://input', false, null, 0, CORE_BACKUP_CHUNK_LIMIT + 1);
        $length = is_string($data) ? strlen($data) : 0;
        if (!$length || $length > CORE_BACKUP_CHUNK_LIMIT || $upload['offset'] + $length > $upload['size']) {
            throw new CoreBackupException('اندازهٔ بخش دریافت‌شده نامعتبر است.');
        }
        if (@file_put_contents($upload['path'], $data, FILE_APPEND) !== $length) {
            coreBackupDiscardUpload();
            throw new CoreBackupException('ذخیرهٔ بخش فایل روی سرور ممکن نشد. فضای موقت سرور را بررسی کنید.');
        }
        $upload['offset'] += $length;
        $upload['updated'] = time();
        $_SESSION['core_backup_upload'] = $upload;
        return ['offset' => $upload['offset']];
    }
    if ($step !== 'finish' || $upload['offset'] !== $upload['size']) {
        throw new CoreBackupException('همهٔ بخش‌های فایل دریافت نشده‌اند.');
    }

    $stream = null;
    try {
        $stream = @fopen($upload['path'], 'rb');
        $stat = $stream ? fstat($stream) : false;
        if (($stat['size'] ?? null) !== $upload['size']) {
            throw new CoreBackupException('فایل موقت کامل نیست یا سرور نتوانست آن را بخواند.');
        }
        coreBackupRestore(coreBackupConnection(), $stream);
        $_SESSION['health_backup_message'] = 'داده‌های پایگاه داده با موفقیت بازیابی شدند.';
        return [];
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        coreBackupDiscardUpload();
    }
}
