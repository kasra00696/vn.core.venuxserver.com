<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/includes/wallet_continuation.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/invoice_creation.php';
require_once __DIR__ . '/includes/display.php';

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
$user = $invoice = null;
$balance = null;
$walletLoginUrl = '/user_login.php?continue=wallet';
$error = '';
$amount = 50000;
$requestKey = bin2hex(random_bytes(16));
$canPay = false;
$transactions = [];
$walletInvoices = [];
$historyError = false;
$transactionPage = max(1, min(100000, (int)($_GET['transactions_page'] ?? 1)));
$invoicePage = max(1, min(100000, (int)($_GET['invoices_page'] ?? 1)));
$transactionOffset = ($transactionPage - 1) * 50;
$invoiceOffset = ($invoicePage - 1) * 50;
$historyFrom = coreDateFilter($_GET['from'] ?? null);
$historyThrough = coreDateFilter($_GET['through'] ?? null);
$historyType = $_GET['type'] ?? '';
$historyType = in_array($historyType, ['deposit', 'withdraw', 'gateway_deposit', 'service_refund', 'service_purchase', 'market_purchase', 'admin_adjustment'], true) ? $historyType : '';
$historyStatus = $_GET['status'] ?? '';
$historyStatus = in_array($historyStatus, ['paid', 'pending', 'expired', 'failed', 'canceled'], true) ? $historyStatus : '';
$historyFilters = ['from' => $historyFrom, 'through' => $historyThrough, 'type' => $historyType, 'status' => $historyStatus];
$historyPageUrl = static fn(int $tx, int $inv): string => '/user_wallet.php?' . http_build_query(
    array_filter($historyFilters) + ['transactions_page' => $tx, 'invoices_page' => $inv]
) . '#history';

try {
    if (coreBrowserSessionHash() !== null) {
        $pdo = getDBConnection();
        $user = resumeCoreBrowserSession($pdo, '', '', '')['user'] ?? null;
    }

    if (!$user) {
        $walletLoginUrl = '/user_login.php' . walletContinuationQuery(rememberWalletDestination($number, $result));
        if ($method === 'POST') {
            header('Location: ' . $walletLoginUrl, true, 303);
            exit;
        }
    } else {
        $userId = (int)$user['id'];
        $lookup = $pdo->prepare('SELECT balance_irr - locked_balance_irr available,locked_balance_irr FROM wallets WHERE user_id = ?');
        $lookup->execute([$userId]);
        $balances = $lookup->fetch();
        $storedBalance = $balances['available'] ?? false;
        $reserved = (int)($balances['locked_balance_irr'] ?? 0);
        $balance = $storedBalance === false ? null : (int)$storedBalance;
        $canPay = VenuxModuleManager::isModuleEnabled('payment_zarinpal');

        if ($number === '' && $method === 'GET') {
            try {
                $txWhere = ['w.user_id = ?'];
                $invoiceWhere = ['user_id = ?', "(client_id = ? OR EXISTS (SELECT 1 FROM invoice_integrations m WHERE m.invoice_id=i.id AND m.payment_kind='wallet_topup'))"];
                $txParams = [$userId];
                $invoiceParams = [$userId, CORE_WALLET_CLIENT];
                if ($historyFrom !== '') {
                    $txWhere[] = 't.created_at >= ?';
                    $invoiceWhere[] = 'created_at >= ?';
                    $txParams[] = $invoiceParams[] = $historyFrom;
                }
                if ($historyThrough !== '') {
                    $txWhere[] = 't.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                    $invoiceWhere[] = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)';
                    $txParams[] = $invoiceParams[] = $historyThrough;
                }
                if ($historyType !== '') {
                    $txWhere[] = 't.type = ?';
                    $txParams[] = $historyType;
                }
                if ($historyStatus !== '') $invoiceWhere[] = coreInvoiceFilter($historyStatus);
                $history = $pdo->prepare('SELECT t.amount, t.balance_after, t.type, t.created_at,t.service_source,t.reference_id,
                    (SELECT i.amount_irr FROM invoices i WHERE i.user_id=w.user_id AND i.authority=t.authority_code
                        AND i.client_id=t.service_source AND i.status="paid" AND i.payment_ref_id=t.reference_id LIMIT 1) paid_amount
                    FROM wallet_transactions t JOIN wallets w ON w.id = t.wallet_id
                    WHERE ' . implode(' AND ', $txWhere) . ' ORDER BY t.id DESC LIMIT 51 OFFSET ' . $transactionOffset);
                $history->execute($txParams);
                $transactions = $history->fetchAll();
                $history = $pdo->prepare('SELECT i.invoice_num, i.amount_irr, i.authority, i.status, i.created_at, (i.expires_at <= NOW()) AS checkout_expired
                    FROM invoices i WHERE ' . implode(' AND ', $invoiceWhere) . ' ORDER BY id DESC LIMIT 51 OFFSET ' . $invoiceOffset);
                $history->execute($invoiceParams);
                $walletInvoices = $history->fetchAll();
                $moreTransactions = count($transactions) > 50;
                $moreInvoices = count($walletInvoices) > 50;
                $transactions = array_slice($transactions, 0, 50);
                $walletInvoices = array_slice($walletInvoices, 0, 50);
            } catch (Throwable $e) {
                $historyError = true;
                error_log('Wallet history query failed');
            }
        }

        if ($number !== '') {
            $candidate = findInvoice($pdo, $number);
            if ($candidate && (int)$candidate['user_id'] === $userId && ($candidate['client_id'] === CORE_WALLET_CLIENT || $candidate['payment_kind'] === 'wallet_topup')) {
                $invoice = $candidate;
            } else {
                http_response_code(404);
                $error = 'رسید شارژ یافت نشد.';
            }
        }

        if ($method === 'POST') {
            $submittedKey = $_POST['request_key'] ?? '';
            $rawAmount = $_POST['amount_toman'] ?? '';
            $digits = is_string($rawAmount) ? coreAsciiDigits(trim($rawAmount)) : '';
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
    $incident = bin2hex(random_bytes(8));
    error_log('Wallet checkout failed [' . $incident . ']');
    http_response_code(503);
    $error = 'کیف پول موقتاً در دسترس نیست. شناسه پیگیری: ' . $incident;
}

$csrfToken = $user ? generateCsrfToken() : '';
require __DIR__ . '/modules/payment_zarinpal/views/wallet.php';
