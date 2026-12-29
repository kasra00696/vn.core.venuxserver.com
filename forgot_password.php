<?php
/**
 * Venux Core - Password Reset Router & API Gateway
 * مسیریابی درخواست‌های بازیابی رمز عبور به ماژول password_reset یا اندپوینت‌های API
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/core/ModuleManager.php';
require_once __DIR__ . '/includes/client_auth.php';

$pdo = getDBConnection();
require_once __DIR__ . '/includes/sso.php';
[$redirectUri, $ssoState, , $ssoChallenge] = ssoBrowserRequest();
$ssoQuery = ssoBrowserQuery($redirectUri, $ssoState, $ssoChallenge);
require_once __DIR__ . '/includes/wallet_continuation.php';
$continueToWallet = walletContinuationRequested($redirectUri);
$accountQuery = $continueToWallet ? walletContinuationQuery() : $ssoQuery;
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$isJson = (
    apiContentType() === 'application/json' ||
    (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
    (!empty($_POST['format']) && $_POST['format'] === 'json') ||
    (!empty($_GET['format']) && $_GET['format'] === 'json')
);

// بررسی فعال بودن ماژول بازیابی رمز عبور
if (!VenuxModuleManager::isModuleEnabled('password_reset')) {
    if ($isJson) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success'    => false,
            'error_code' => 'MODULE_DISABLED',
            'message'    => 'ماژول بازیابی رمز عبور (password_reset) در حال حاضر غیرفعال است.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(503);
    ?>
    <!DOCTYPE html>
    <html lang="fa" dir="rtl" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>سرویس بازیابی رمز غیرفعال است | Venux Core</title>
        <link rel="stylesheet" href="/assets/css/tailwind.css">
        <link rel="stylesheet" href="assets/css/style.css">
    </head>
    <body class="bg-[#EFE7DB] dark:bg-[#070B16] text-[#0F172A] dark:text-[#F8FAFC] min-h-screen flex items-center justify-center p-4">
        <div class="max-w-md w-full bg-white/85 dark:bg-slate-900/85 backdrop-blur-2xl border border-slate-200/80 dark:border-slate-800/80 rounded-3xl p-8 text-center shadow-xl">
            <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20 mb-4">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                <span>ماژول بازیابی رمز موقتاً غیرفعال است</span>
            </div>
            <h2 class="text-lg font-black text-slate-800 dark:text-slate-100 mb-2">سرویس بازیابی در دسترس نیست</h2>
            <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-6">
                سرویس کدهای یک‌بارمصرف OTP موقتاً متوقف است. لطفاً جهت بازنشانی با پشتیبانی تماس بگیرید.
            </p>
            <a href="user_login.php<?= htmlspecialchars($accountQuery, ENT_QUOTES, 'UTF-8'); ?>" class="inline-flex items-center justify-center px-6 py-2.5 rounded-xl text-xs font-bold bg-blue-600 text-white hover:bg-blue-700 transition">
                بازگشت به صفحه ورود
            </a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

require_once __DIR__ . '/modules/password_reset/service.php';

// پردازش درخواست‌های API و فرم‌های AJAX
if ($isJson && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Allow: POST');
    apiError(405, 'متد ارسالی نامعتبر است.');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $data = apiRequestBody();
    foreach (['identifier', 'channel', 'code', 'reset_token', 'new_password'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            apiError(400, 'فرمت اطلاعات بازیابی نامعتبر است.');
        }
    }

    try {
        $requestId = 0;
        if (($data['action'] ?? '') === 'verify_otp') {
            $lookup = $pdo->prepare('SELECT request_id FROM core_recovery_challenges WHERE public_id = ? AND expires_at > NOW()');
            $lookup->execute([filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT) ?: 0]);
            $requestId = (int)$lookup->fetchColumn();
        }
        $service = ($data['action'] ?? '') === 'request_otp' ? integrationClient('sso.browser_session') : null;
        $result = match ($data['action'] ?? '') {
            'request_otp' => initiatePasswordReset($pdo, trim($data['identifier'] ?? ''), trim($data['channel'] ?? 'auto'),
                coreRecoveryClientIp($service), $service['id'] ?? ''),
            'verify_otp' => verifyPasswordResetOtp(
                $pdo, $requestId, coreAsciiDigits(trim($data['code'] ?? ''))
            ),
            'complete_reset' => completePasswordReset($pdo, trim($data['reset_token'] ?? ''), $data['new_password'] ?? ''),
            default => ['success' => false, 'message' => 'عملیات بازیابی نامعتبر است.'],
        };
        apiResponse($result['success'] ? 200 : 400, $result);
    } catch (Throwable $e) {
        coreIncident($pdo, 'recovery.request', $e);
        apiError(503, 'سرویس بازیابی رمز موقتاً در دسترس نیست.');
    }
}

// نمایش پوسته کاربری ماژول
$companyName = getSystemSetting($pdo, 'company_name', 'اکوسیستم یکپارچه ونوکس');
$configChannel = getSystemSetting($pdo, 'password_reset_default_channel', 'user_choice');
$isSmsEnabled = VenuxModuleManager::isModuleEnabled('sms_kavenegar');
require_once __DIR__ . '/modules/password_reset/views/forgot_view.php';
