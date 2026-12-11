<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/invoice_creation.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}

$number = $_GET['invoice'] ?? '';
$number = is_string($number) && preg_match('/^INV-[a-f0-9]{32}$/D', $number) ? $number : '';
$result = $_GET['result'] ?? '';
$result = in_array($result, ['pending', 'failed'], true) ? $result : '';
$route = '/user_wallet.php';
$user = $invoice = null;
$balance = 0;
$error = '';
$amount = 50000;
$requestKey = bin2hex(random_bytes(16));
$canPay = false;

try {
    if (coreBrowserSessionHash() !== null) {
        $pdo = getDBConnection();
        $user = resumeCoreBrowserSession($pdo, '', '', '')['user'] ?? null;
    }

    if (!$user) {
        startSecureSession();
        $query = http_build_query(array_filter([
            'invoice' => $number,
            'result' => $result,
        ]));
        $_SESSION['wallet_next'] = $route . ($query === '' ? '' : '?' . $query);
        if ($method === 'POST') {
            header('Location: /user_login.php?continue=wallet', true, 303);
            exit;
        }
    } else {
        $userId = (int)$user['id'];
        $lookup = $pdo->prepare('SELECT balance_irr FROM wallets WHERE user_id = ?');
        $lookup->execute([$userId]);
        $balance = (int)$lookup->fetchColumn();
        $canPay = VenuxModuleManager::isModuleEnabled('payment_zarinpal');

        if ($number !== '') {
            $candidate = findInvoice($pdo, $number);
            if ($candidate && (int)$candidate['user_id'] === $userId && $candidate['client_id'] === CORE_WALLET_CLIENT) {
                $invoice = $candidate;
            } else {
                http_response_code(404);
                $error = 'رسید شارژ یافت نشد.';
            }
        }

        if ($method === 'POST') {
            $submittedKey = $_POST['request_key'] ?? '';
            $rawAmount = $_POST['amount_toman'] ?? '';
            $digits = is_string($rawAmount) ? strtr(trim($rawAmount), [
                '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4', '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
                '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4', '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
            ]) : '';
            $validated = ctype_digit($digits) ? filter_var(ltrim($digits, '0'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1000, 'max_range' => intdiv(PHP_INT_MAX, 10)],
            ]) : false;

            if (!verifyCsrfToken($_POST['csrf_token'] ?? '') ||
                !is_string($submittedKey) || !preg_match('/^[a-f0-9]{32}$/D', $submittedKey)) {
                http_response_code(400);
                $error = 'فرم شارژ منقضی شده است. دوباره تلاش کنید.';
            } elseif ($validated === false) {
                http_response_code(400);
                $error = 'مبلغ شارژ را به تومان و حداقل ۱٬۰۰۰ تومان وارد کنید.';
            } elseif (!$canPay) {
                http_response_code(503);
                $error = 'صدور فاکتور موقتاً غیرفعال است.';
            } else {
                $amount = $validated;
                $requestKey = $submittedKey;
                session_write_close();
                [$code, $response] = issueInvoice(
                    $pdo, CORE_WALLET_CLIENT, $userId, $amount * 10, 'شارژ کیف پول ونوکس',
                    '', '', $userId . ':' . $requestKey, 'wallet_topup'
                );
                if ($response['success']) {
                    header('Location: /pay.php?invoice=' . rawurlencode($response['invoice_num']), true, 303);
                    exit;
                }
                http_response_code($code);
                $error = $response['message'];
            }
        }
    }
} catch (Throwable $e) {
    error_log('Wallet checkout: ' . $e->getMessage());
    http_response_code(503);
    $error = 'کیف پول موقتاً در دسترس نیست. دوباره تلاش کنید.';
}

$csrfToken = $user ? generateCsrfToken() : '';
require __DIR__ . '/modules/payment_zarinpal/views/wallet.php';
