<?php
/**
 * Venux Core - Root Dispatcher
 * هدایت‌کننده هوشمند به صفحه کنترل یا ورود
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/auth.php';

startSecureSession();

if (isAdminLoggedIn()) {
    header('Location: control/');
    exit;
}

header('Location: login.php');
exit;
