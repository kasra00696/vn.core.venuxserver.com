<?php

if (!defined('VENUX_CORE')) {
    exit;
}

function readControlData(string $source, callable $read): mixed
{
    try {
        $data = $read();
        $_SESSION['control_data_read'][$source] = time();
        return $data;
    } catch (Throwable $e) {
        $reference = bin2hex(random_bytes(6));
        $GLOBALS['controlDataErrors'][$source] = $reference;
        error_log("Control data {$source} [{$reference}]: " . $e->getMessage());
        return null;
    }
}

function controlDataUnavailable(string $source): string
{
    $time = $_SESSION['control_data_read'][$source] ?? null;
    $status = 'داده در دسترس نیست.';
    $status .= $time ? ' آخرین خواندن موفق ' . date('Y-m-d H:i T', $time) : ' زمان آخرین خواندن موفق ثبت نشده است.';
    if (isset($GLOBALS['controlDataErrors'][$source])) {
        $status .= ' شناسه رخداد ' . $GLOBALS['controlDataErrors'][$source];
    }
    return $status;
}

function controlMetric(int|float|null $value, string $source, string $suffix = ''): string
{
    if ($value !== null) {
        return number_format($value) . $suffix;
    }
    return '<span class="text-xs font-normal" role="status">' . htmlspecialchars(controlDataUnavailable($source)) . '</span>';
}
