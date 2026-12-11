<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/invoice_payment.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$number = $_GET['invoice'] ?? $_GET['invoice_num'] ?? '';
if (!is_string($number) || trim($number) === '') {
    http_response_code(400);
    exit('شماره فاکتور لازم است.');
}

try {
    $pdo = getDBConnection();
    $invoice = findInvoice($pdo, trim($number));
    if (!$invoice) {
        http_response_code(404);
        exit('فاکتور یافت نشد.');
    }

    $status = invoiceStatus($invoice);
    if ($status === 'paid') {
        invoiceReturn($invoice, 'success');
    }
    if ($status !== 'pending' || empty($invoice['authority'])) {
        invoiceReturn($invoice, $status === 'expired' ? 'expired' : 'failed');
    }
    if (!VenuxModuleManager::isModuleEnabled('payment_zarinpal')) {
        http_response_code(503);
        exit('شروع پرداخت موقتاً غیرفعال است.');
    }
    $gatewayUrl = invoiceGatewayUrl($invoice, $pdo);
    if (($_GET['gateway'] ?? '') === 'zaringate') {
        $gatewayUrl .= '/ZarinGate';
    }
    header('Location: ' . $gatewayUrl, true, 303);
    exit;
} catch (Throwable $e) {
    error_log('Payment link: ' . $e->getMessage());
    http_response_code(503);
    exit('سرویس پرداخت موقتاً در دسترس نیست.');
}
