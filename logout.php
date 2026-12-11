<?php
/**
 * Venux Core - Admin Logout Handler
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('برای خروج، صفحهٔ مدیریت را تازه‌سازی کنید و دوباره تلاش کنید.');
}

adminLogout();

header('Location: login.php', true, 303);
exit;
