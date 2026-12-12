<?php

if (!defined('VENUX_CORE')) {
    exit;
}

function coreToman(int $rials): string
{
    $toman = intdiv($rials, 10);
    $remainder = abs($rials % 10);
    return ($rials < 0 ? '−' : '') . number_format(abs($toman)) . ' تومان'
        . ($remainder ? ' و ' . $remainder . ' ریال' : '');
}

function coreDisplayDate(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    try {
        $date = new DateTimeImmutable($value);
        if (class_exists(IntlDateFormatter::class)) {
            static $formatter = null;
            $formatter ??= new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::SHORT,
                IntlDateFormatter::SHORT, date_default_timezone_get(), IntlDateFormatter::TRADITIONAL, 'yyyy/MM/dd HH:mm');
            return $formatter->format($date) ?: $date->format('Y/m/d H:i');
        }
        return $date->format('Y/m/d H:i');
    } catch (Exception $e) {
        return '—';
    }
}

function coreDateFilter(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
        || (int)$parts[1] < 1000 || (int)$parts[1] >= 9999
        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        return '';
    }
    return $value;
}
