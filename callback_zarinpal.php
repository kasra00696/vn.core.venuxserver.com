<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/client_auth.php';
require_once __DIR__ . '/includes/invoice_payment.php';

$number = is_string($_GET['invoice'] ?? null) ? trim($_GET['invoice']) : '';
$authority = $_GET['Authority'] ?? $_GET['authority'] ?? '';
$status = $_GET['Status'] ?? $_GET['status'] ?? '';
$authority = is_string($authority) ? trim($authority) : '';
if ($authority === '') {
    http_response_code(400);
    exit('شناسه درگاه لازم است.');
}

$pdo = getDBConnection();
try {
    $invoice = findInvoice($pdo, $number, $authority);
    if (!$invoice || !hash_equals((string)$invoice['authority'], $authority)) {
        http_response_code(404);
        exit('فاکتور معتبر یافت نشد.');
    }

    if ($invoice['status'] === 'paid') {
        invoiceReturn($invoice, 'success');
    }
    // A canceled browser return is not authoritative. Leave the stored state intact.
    if (!is_string($status) || strtoupper($status) !== 'OK') {
        invoiceReturn($invoice, invoiceStatus($invoice) === 'expired' ? 'expired' : 'failed');
    }

    // Verify even after the checkout window, so an already paid charge can settle.
    $settled = verifyInvoicePayment($pdo, $invoice);
    if ($settled) {
        invoiceReturn($settled, 'success');
    }
    $current = findInvoice($pdo, $invoice['invoice_num']);
    if (($current['status'] ?? '') === 'paid') {
        invoiceReturn($current, 'success');
    }
    invoiceReturn($invoice, 'pending');
} catch (Throwable $e) {
    error_log('Payment settlement for ' . $number . ': ' . $e->getMessage());
    if (!empty($invoice)) {
        http_response_code(503);
        invoiceReturn($invoice, 'pending');
    }
    http_response_code(503);
    exit('سرویس پرداخت موقتاً در دسترس نیست.');
}
