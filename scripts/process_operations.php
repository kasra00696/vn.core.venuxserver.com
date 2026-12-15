<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!defined('VENUX_CORE')) define('VENUX_CORE',true);
$root = dirname(__DIR__);
if (isset($argv[1])) {
    $credentials = realpath($argv[1]);
    if (!$credentials || !is_readable($credentials)) {
        fwrite(STDERR,"Cannot read installed database credentials.\n");
        exit(1);
    }
    $root = dirname($credentials, 2);
    require_once $credentials;
    if (!is_file($root . '/includes/worker.php') || !is_file($root . '/config/release.php')) {
        fwrite(STDERR,"Waiting for deployed Core worker.\n");
        exit(1);
    }
}
require $root . '/includes/worker.php';
