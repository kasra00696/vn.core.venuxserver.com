<?php
/**
 * Venux Core - Client Login Portal & Router
 * مسیریابی درخواست‌های ورود به ماژول رابط کاربری auth_ui یا پاسخ API
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/client_auth.php';

$pdo = getDBConnection();
require_once __DIR__ . '/includes/sso.php';
[$redirectUri, $ssoState, $ssoClient, $ssoChallenge] = ssoBrowserRequest();
$ssoQuery = ssoBrowserQuery($redirectUri, $ssoState, $ssoChallenge);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$isJson = $redirectUri === '' && (
    str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ||
    (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
    (!empty($_POST['format']) && $_POST['format'] === 'json') ||
    (!empty($_GET['format']) && $_GET['format'] === 'json')
);

$errorMessage = '';
$resultData = null;
$continueToWallet = false;
$accountQuery = $ssoQuery;
$method = $_SERVER['REQUEST_METHOD'];
$authUiEnabled = VenuxModuleManager::isModuleEnabled('auth_ui');

if ($method === 'POST' && $isJson) {
    $json = json_decode(file_get_contents('php://input'), true);
    $input = array_replace($_POST, is_array($json) ? $json : []);
    $identifier = $input['identifier'] ?? $input['username'] ?? '';
    $password = $input['password'] ?? '';
    $res = is_string($identifier) && is_string($password)
        ? attemptClientLogin($pdo, $identifier, $password, true, $input['otp'] ?? '')
        : ['success' => false, 'message' => 'اطلاعات ورود نامعتبر است.'];
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$isJson && $authUiEnabled) {
    require_once __DIR__ . '/includes/wallet_continuation.php';
    $continueToWallet = walletContinuationRequested($redirectUri);
    $continueToAccount = $redirectUri === '' && ($_GET['continue'] ?? '') === 'account';
    $loginAction = 'user_login.php' . ($continueToWallet ? walletContinuationQuery() : ($continueToAccount ? '?continue=account' : ''));
    $accountQuery = $continueToWallet ? walletContinuationQuery() : $ssoQuery;
    try {
        if ($method === 'GET') {
            $resultData = resumeCoreBrowserSession($pdo, $redirectUri, $ssoClient, $ssoChallenge);
            if ($resultData !== null && $resultData['code'] !== null) {
                integrationRedirect($redirectUri, ['code' => $resultData['code'], 'state' => $ssoState]);
            }
            if (($continueToWallet || $continueToAccount) && $resultData !== null) {
                header('Location: ' . ($continueToWallet ? walletDestination() : '/account.php'), true, 303);
                exit;
            }
        } elseif ($method === 'POST') {
            if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
                http_response_code(400);
                $errorMessage = 'فرم ورود منقضی شده است. لطفاً دوباره تلاش کنید.';
            } elseif (($_POST['action'] ?? '') === 'logout') {
                endCoreBrowserSession($pdo);
                header('Location: user_login.php', true, 303);
                exit;
            } else {
                $identifier = $_POST['identifier'] ?? $_POST['username'] ?? '';
                $password = $_POST['password'] ?? '';
                $pdo->beginTransaction();
                $res = is_string($identifier) && is_string($password)
                    ? attemptClientLogin($pdo, $identifier, $password, false, $_POST['otp'] ?? '')
                    : ['success' => false, 'message' => 'اطلاعات ورود نامعتبر است.'];
                if (!$res['success']) {
                    $pdo->commit();
                    $errorMessage = $res['message'];
                } else {
                    $userId = (int)$res['user']['id'];
                    $browserToken = createCoreBrowserSession($pdo, $userId);
                    $code = $redirectUri === '' ? null : createSsoCode($pdo, $userId, $redirectUri, $ssoClient, $ssoChallenge);
                    $pdo->commit();
                    setCoreBrowserSessionCookie($browserToken);
                    if ($code !== null) {
                        integrationRedirect($redirectUri, ['code' => $code, 'state' => $ssoState]);
                    }
                    header('Location: ' . ($continueToWallet ? walletDestination() : '/account.php'), true, 303);
                    exit;
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Browser login: ' . $e->getMessage());
        http_response_code(503);
        $errorMessage = 'ورود یکپارچه موقتاً در دسترس نیست. لطفاً دوباره تلاش کنید.';
    }
}

// بررسی وضعیت فعال بودن ماژول auth_ui برای نمایش پوسته گرافیکی
// رعایت دقیق اصل هویت محرمانه پنل ادمین (Hidden Admin Rule): هیچ لینکی به پنل ادمین نباید باشد
if (!$authUiEnabled) {
    http_response_code(503);
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>رابط کاربری ورود غیرفعال است | Venux Core</title>
        <link rel="stylesheet" href="/assets/css/tailwind.css">
        <link rel="stylesheet" href="assets/css/style.css">
    </head>
    <body class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 text-center shadow-xl">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20 mb-4">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                <span>ماژول رابط کاربری موقتاً غیرفعال است</span>
            </div>
            <h2 class="text-lg font-black text-slate-800 dark:text-slate-100 mb-2">سرویس ورود تحت وب در دسترس نیست</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-6">
                پوسته گرافیکی ورود کاربران در حال حاضر غیرفعال است. سامانه‌های متصل می‌توانند مستقیماً از وب‌سرویس RESTful API هسته استفاده نمایند.
            </p>
        </div>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/includes/auth.php';
$csrfToken = generateCsrfToken();
require __DIR__ . '/modules/auth_ui/views/login_view.php';
