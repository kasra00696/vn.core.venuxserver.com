<?php
/**
 * Venux Core - Client Registration Router
 * مسیریابی درخواست‌های ثبت‌نام به ماژول رابط کاربری auth_ui یا پاسخ API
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
require_once __DIR__ . '/includes/wallet_continuation.php';
$continueToWallet = walletContinuationRequested($redirectUri);
$accountQuery = $continueToWallet ? walletContinuationQuery() : $ssoQuery;
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$isJson = $redirectUri === '' && (
    str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ||
    (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
    (!empty($_POST['format']) && $_POST['format'] === 'json') ||
    (!empty($_GET['format']) && $_GET['format'] === 'json')
);

// اگر درخواست خام JSON است، هسته ثبت‌نام را مستقیماً انجام می‌دهد حتی اگر ماژول auth_ui غیرفعال باشد
if ($isJson) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $json = json_decode(file_get_contents('php://input'), true);
        $res = attemptClientRegister($pdo, array_replace($_POST, is_array($json) ? $json : []));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'متد ارسالی نامعتبر است.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// بررسی وضعیت فعال بودن ماژول auth_ui برای نمایش پوسته گرافیکی
// رعایت دقیق اصل هویت محرمانه پنل ادمین (Hidden Admin Rule): هیچ لینکی به پنل ادمین نباید باشد
if (!VenuxModuleManager::isModuleEnabled('auth_ui')) {
    http_response_code(503);
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>رابط کاربری ثبت‌نام غیرفعال است | Venux Core</title>
        <link rel="stylesheet" href="/assets/css/tailwind.css">
        <link rel="stylesheet" href="assets/css/style.css">
    </head>
    <body class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 text-center shadow-xl">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20 mb-4">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                <span>ماژول ثبت‌نام موقتاً غیرفعال است</span>
            </div>
            <h2 class="text-lg font-black text-slate-800 dark:text-slate-100 mb-2">سرویس ثبت‌نام تحت وب در دسترس نیست</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed">
                پوسته گرافیکی ثبت‌نام کاربران در حال حاضر متوقف است. لطفاً بعداً مراجعه فرمایید یا از طریق API اقدام کنید.
            </p>
        </div>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/includes/auth.php';
$csrfToken = generateCsrfToken();
$errorMessage = '';
$resultData = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    http_response_code(400);
    $errorMessage = 'فرم ثبت‌نام منقضی شده است. لطفاً دوباره تلاش کنید.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sso = $redirectUri === '' ? null : [
        'redirect_uri' => $redirectUri,
        'client_id' => $ssoClient,
        'code_challenge' => $ssoChallenge,
    ];
    $res = attemptClientRegister($pdo, $_POST, issueToken: false, sso: $sso, rememberBrowser: true);

    if ($res['success']) {
        if ($sso !== null) {
            integrationRedirect($redirectUri, ['code' => $res['sso_code'], 'state' => $ssoState]);
        }
        $resultData = $res;
    } else {
        $errorMessage = $res['message'];
    }
}
require_once __DIR__ . '/modules/auth_ui/views/register_view.php';
