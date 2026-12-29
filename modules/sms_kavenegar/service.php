<?php
/**
 * Venux Core - Module: SMS Kavenegar Service Engine
 * کدهای ارتباطی با وب‌سرویس پیامک کاوه‌نگار، اعتبارسنجی و ثبت لاگ
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once dirname(dirname(__DIR__)) . '/config/database.php';
require_once __DIR__ . '/../../includes/external_transport.php';
require_once __DIR__ . '/../../includes/telemetry.php';

const KAVENEGAR_DEFAULT_MOBILE_VERIFICATION_TEMPLATE = 'VenuxMobileVerify';

function kavenegarMobileVerificationTemplate(PDO $pdo): string
{
    $template = trim(getSystemSetting($pdo, 'kavenegar_mobile_verification_template'));
    return $template === '' ? KAVENEGAR_DEFAULT_MOBILE_VERIFICATION_TEMPLATE : $template;
}

function sendKavenegarMobileVerification(PDO $pdo, string $receptor, string $code, ?int $userId = null): array
{
    if (!preg_match('/^[0-9]{6}$/D', $code)) {
        return ['success' => false, 'message' => 'کد تأیید باید ۶ رقم باشد.'];
    }

    return sendKavenegarLookup($pdo, $receptor, kavenegarMobileVerificationTemplate($pdo), $code, userId: $userId);
}

/**
 * نرمال‌سازی شماره موبایل به فرمت استاندارد 09xxxxxxxxx
 */
function kavenegarNormalizePhone(?string $phone): ?string
{
    if (empty($phone)) {
        return null;
    }

    $persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $arabic  = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $english = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    $phone = str_replace($persian, $english, $phone);
    $phone = str_replace($arabic, $english, $phone);

    $digits = preg_replace('/[^0-9]/', '', $phone);

    if (str_starts_with($digits, '0098')) {
        $digits = '0' . substr($digits, 4);
    } elseif (str_starts_with($digits, '98')) {
        $digits = '0' . substr($digits, 2);
    } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
        $digits = '0' . $digits;
    }

    if (preg_match('/^09[0-9]{9}$/', $digits)) {
        return $digits;
    }

    return null;
}

/**
 * ترجمه رسمی کدهای خطای وب‌سرویس کاوه‌نگار به فارسی
 */
function getKavenegarErrorMessage(int $code): string
{
    $map = [
        200 => 'درخواست با موفقیت تایید و پردازش شد.',
        400 => 'پارامترهای ارسالی به وب‌سرویس کاوه‌نگار ناقص یا نامعتبر هستند.',
        401 => 'کلید دسترسی (API Key) کاوه‌نگار نامعتبر است یا حساب کاربری غیرفعال است.',
        402 => 'عملیات ارسال پیامک با شکست مواجه شد.',
        403 => 'کد اعتبارسنجی یا پارامتر ارسالی نامعتبر است.',
        404 => 'متد یا اندپوینت وب‌سرویس مورد نظر در سرور کاوه‌نگار یافت نشد.',
        405 => 'نوع متد فراخوانی نامعتبر است (باید POST یا GET باشد).',
        406 => 'پارامترهای الزامی ارسالی خالی هستند.',
        407 => 'دسترسی به اطلاعات مورد نظر برای این کاربر یا کلید امکان‌پذیر نیست.',
        409 => 'سرورهای کاوه‌نگار در حال حاضر قادر به پاسخگویی نیستند؛ مجدداً تلاش فرمایید.',
        411 => 'شماره دریافت‌کننده (گیرنده پیامک) نامعتبر است.',
        412 => 'شماره ارسال‌کننده (خط اختصاصی فرستنده) نامعتبر است یا به پنل شما تعلق ندارد.',
        413 => 'متن پیامک خالی است یا طول آن از حد مجاز بیشتر است.',
        414 => 'حجم رکوردها یا شماره‌های ارسالی از سقف مجاز بیشتر است.',
        415 => 'دسته‌بندی پیامک نامعتبر است.',
        416 => 'آی‌پی سرور شما توسط فایروال کاوه‌نگار مسدود شده یا در لیست مجاز قرار ندارد.',
        417 => 'تاریخ ارسال زمان‌بندی‌شده نامعتبر است.',
        418 => 'اعتبار ریالی حساب کاوه‌نگار شما کافی نیست؛ لطفاً پنل را شارژ فرمایید.',
        419 => 'متن پیامک ارسالی شامل کلمات فیلترشده یا غیرمجاز مخابراتی است.',
        420 => 'استفاده از این خط ارسال‌کننده برای این کلید مجاز نیست.',
        422 => 'داده‌های ارسالی قابل پردازش نیستند.',
        424 => 'الگوی اعتبارسنجی (Template) در پنل کاوه‌نگار ثبت نشده یا تایید نگردیده است.',
        426 => 'استفاده از این متد نیازمند فعال‌سازی سرویس پیشرفته است.',
        427 => 'استفاده از این خط به مجوز ارسال در پنل کاوه‌نگار نیاز دارد.',
        428 => 'ارسال کد از طریق تماس تلفنی امکان‌پذیر نیست.',
        431 => 'ساختار توکن الگو نامعتبر است.',
        432 => 'متغیر توکن در متن الگوی تأییدشده پیدا نشد.'
    ];

    return $map[$code] ?? "کد خطای ناشناخته کاوه‌نگار: {$code}";
}

/**
 * ارسال پیامک ساده متنی از طریق کاوه‌نگار (sms/send.json)
 */
function sendKavenegarSms(
    PDO $pdo,
    string $receptor,
    string $message,
    ?string $sender = null,
    ?int $userId = null,
    bool $logMessage = true,
    ?int $localId = null
): array {
    $apiKey    = trim(getSystemSetting($pdo, 'kavenegar_api_key', ''));
    $defSender = trim(getSystemSetting($pdo, 'kavenegar_sender', ''));
    $isEnabled = (getSystemSetting($pdo, 'kavenegar_status', '1') === '1');

    if (!$isEnabled) {
        return [
            'success' => false,
            'message' => 'ارسال پیامک در تنظیمات هسته مرکزی ونوکس غیرفعال شده است.'
        ];
    }

    if (empty($apiKey)) {
        return [
            'success' => false,
            'message' => 'کلید دسترسی (API Key) کاوه‌نگار در تنظیمات هسته ونوکس ذخیره نشده است.'
        ];
    }

    $cleanReceptor = kavenegarNormalizePhone($receptor);
    if (!$cleanReceptor) {
        return [
            'success' => false,
            'message' => 'شماره موبایل گیرنده نامعتبر است (باید با 09 شروع شده و ۱۱ رقم باشد).'
        ];
    }

    $cleanMessage = trim($message);
    if ($cleanMessage === '') {
        return [
            'success' => false,
            'message' => 'متن پیامک نمی‌تواند خالی باشد.'
        ];
    }

    $effectiveSender = trim($sender ?? '');
    if ($effectiveSender === '') {
        $effectiveSender = $defSender;
    }

    $url = "https://api.kavenegar.com/v1/{$apiKey}/sms/send.json";
    $postData = [
        'receptor' => $cleanReceptor,
        'message'  => $cleanMessage
    ];
    // Omit sender entirely to let Kavenegar use the account's default line.
    if ($effectiveSender !== '') {
        $postData['sender'] = $effectiveSender;
    }
    if ($localId !== null) {
        $postData['localid'] = $localId;
    }

    [$response, $err, $httpCode] = CoreExternalTransport::http($url, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($postData),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);

    if ($err || !$response) {
        $errorDesc = "خطای اتصال به سرورهای کاوه‌نگار: " . ($err ?: "پاسخی دریافت نشد (HTTP {$httpCode})");
        logSmsRecord($pdo, $userId, $cleanReceptor, $effectiveSender, $logMessage ? $cleanMessage : '[redacted]', 'simple', null, null, null, 'failed', null, $errorDesc);
        return [
            'success' => false,
            'message' => $errorDesc
        ];
    }

    $resData = json_decode($response, true);
    if (!is_array($resData) || !isset($resData['return'])) {
        $errorDesc = "پاسخ نامعتبر از وب‌سرویس کاوه‌نگار: " . mb_substr($response, 0, 150);
        logSmsRecord($pdo, $userId, $cleanReceptor, $effectiveSender, $logMessage ? $cleanMessage : '[redacted]', 'simple', null, null, null, 'failed', null, $errorDesc);
        return [
            'success' => false,
            'message' => $errorDesc
        ];
    }

    $retStatus = (int)($resData['return']['status'] ?? 0);
    $retMsg    = (string)($resData['return']['message'] ?? '');

    if ($retStatus === 200 && !empty($resData['entries'][0])) {
        $entry     = $resData['entries'][0];
        $msgId     = (string)($entry['messageid'] ?? '');
        $cost      = (int)($entry['cost'] ?? 0);
        $usedSender= (string)($entry['sender'] ?? $effectiveSender);

        $logId = logSmsRecord($pdo, $userId, $cleanReceptor, $usedSender, $logMessage ? $cleanMessage : '[redacted]', 'simple', null, null, $msgId, 'sent', $cost, null);

        return [
            'success'    => true,
            'message'    => 'پیامک با موفقیت به صف ارسال کاوه‌نگار تحویل داده شد.',
            'message_id' => $msgId,
            'log_id'     => $logId,
            'cost'       => $cost,
            'sender'     => $usedSender
        ];
    }

    $errorDesc = getKavenegarErrorMessage($retStatus);
    if ($retStatus === 412) {
        $errorDesc = ($effectiveSender === ''
            ? 'خط پیش‌فرض پنل کاوه‌نگار برای ارسال پیامک متنی معتبر نیست. در پنل کاوه‌نگار یک خط مجاز برای ارسال متن را به‌عنوان خط پیش‌فرض تنظیم کنید.'
            : 'کاوه‌نگار این خط فرستنده را برای پیامک متنی نپذیرفت. از خط مجاز حساب استفاده کنید.')
            . ' برای ارسال با الگوی تأییدشده، روش Lookup را انتخاب کنید تا کاوه‌نگار خط ارسال را تعیین کند.';
    }
    if ($retMsg !== '') {
        $errorDesc .= " ({$retMsg})";
    }
    logSmsRecord($pdo, $userId, $cleanReceptor, $effectiveSender, $logMessage ? $cleanMessage : '[redacted]', 'simple', null, null, null, 'failed', null, $errorDesc);

    return [
        'success'    => false,
        'status_code'=> $retStatus,
        'message'    => "خطای کاوه‌نگار ({$retStatus}): {$errorDesc}"
    ];
}

/**
 * ارسال پیامک اعتبارسنجی با الگو / وریفای (verify/lookup.json)
 */
function sendKavenegarLookup(
    PDO $pdo,
    string $receptor,
    string $template,
    string $token,
    ?string $token2 = null,
    ?string $token3 = null,
    ?int $userId = null
): array {
    $apiKey    = trim(getSystemSetting($pdo, 'kavenegar_api_key', ''));
    $isEnabled = (getSystemSetting($pdo, 'kavenegar_status', '1') === '1');

    if (!$isEnabled) {
        return [
            'success' => false,
            'message' => 'ارسال پیامک در تنظیمات هسته غیرفعال است.'
        ];
    }

    if (empty($apiKey)) {
        return [
            'success' => false,
            'message' => 'کلید دسترسی (API Key) کاوه‌نگار تنظیم نشده است.'
        ];
    }

    $cleanReceptor = kavenegarNormalizePhone($receptor);
    if (!$cleanReceptor) {
        return [
            'success' => false,
            'message' => 'شماره موبایل گیرنده نامعتبر است.'
        ];
    }

    $cleanTemplate = trim($template);
    if (empty($cleanTemplate)) {
        $cleanTemplate = trim(getSystemSetting($pdo, 'kavenegar_otp_template', 'verify'));
    }

    $cleanToken = str_replace(' ', '_', trim($token));

    $url = 'https://api.kavenegar.com/v1/' . rawurlencode($apiKey) . '/verify/lookup.json';
    $postData = [
        'receptor' => $cleanReceptor,
        'token'    => $cleanToken,
        'template' => $cleanTemplate
    ];

    if ($token2 !== null && trim($token2) !== '') {
        $postData['token2'] = str_replace(' ', '_', trim($token2));
    }
    if ($token3 !== null && trim($token3) !== '') {
        $postData['token3'] = str_replace(' ', '_', trim($token3));
    }

    [$response, $err, $httpCode] = CoreExternalTransport::http($url, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($postData),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);

    $logMsg = "الگوی کاوه‌نگار: {$cleanTemplate}";

    if ($err || !$response) {
        $errorDesc = "خطای اتصال به سرویس اعتبارسنجی کاوه‌نگار (HTTP {$httpCode})";
        $logId = logSmsRecord($pdo, $userId, $cleanReceptor, 'Lookup Service', $logMsg, 'lookup', $cleanTemplate, null, null, 'failed', null, $errorDesc);
        return [
            'success' => false,
            'message' => $errorDesc,
            'log_id' => $logId,
        ];
    }

    $resData = json_decode($response, true);
    if (!is_array($resData) || !isset($resData['return'])) {
        $errorDesc = "پاسخ نامعتبر از سرور کاوه‌نگار (HTTP {$httpCode})";
        $logId = logSmsRecord($pdo, $userId, $cleanReceptor, 'Lookup Service', $logMsg, 'lookup', $cleanTemplate, null, null, 'failed', null, $errorDesc);
        return [
            'success' => false,
            'message' => $errorDesc,
            'log_id' => $logId,
        ];
    }

    $retStatus = (int)($resData['return']['status'] ?? 0);
    $entry = $resData['entries'][0] ?? [];
    $messageId = $entry['messageid'] ?? null;
    $msgId = is_int($messageId) || is_string($messageId) ? (string)$messageId : '';
    if ($httpCode === 200 && $retStatus === 200 && ctype_digit($msgId) && ltrim($msgId, '0') !== '') {
        $cost  = (int)($entry['cost'] ?? 0);

        $logId = logSmsRecord($pdo, $userId, $cleanReceptor, 'Lookup Service', $logMsg, 'lookup', $cleanTemplate, null, $msgId, 'sent', $cost, null);

        return [
            'success'    => true,
            'message'    => 'پیامک اعتبارسنجی برای ارسال به کاوه‌نگار تحویل داده شد.',
            'message_id' => $msgId,
            'log_id'     => $logId,
            'cost'       => $cost
        ];
    }

    // Store only local descriptions. The provider body can echo request data.
    $errorDesc = $retStatus === 200
        ? "پاسخ نامعتبر از سرور کاوه‌نگار (HTTP {$httpCode})"
        : "خطای کاوه‌نگار ({$retStatus}): " . getKavenegarErrorMessage($retStatus);
    $logId = logSmsRecord($pdo, $userId, $cleanReceptor, 'Lookup Service', $logMsg, 'lookup', $cleanTemplate, null, null, 'failed', null, $errorDesc);

    return [
        'success'    => false,
        'status_code'=> $retStatus === 200 ? 502 : $retStatus,
        'message'    => $errorDesc,
        'log_id'     => $logId,
    ];
}

/**
 * دریافت اطلاعات حساب و مانده اعتبار ریالی پنل کاوه‌نگار (account/info.json)
 */
function getKavenegarAccountInfo(string $apiKey): array
{
    $apiKey = trim($apiKey);
    if (empty($apiKey)) {
        return [
            'success' => false,
            'message' => 'کلید وب‌سرویس کاوه‌نگار وارد نشده است.'
        ];
    }

    $url = "https://api.kavenegar.com/v1/{$apiKey}/account/info.json";

    [$response, $err, $httpCode] = CoreExternalTransport::http($url, [
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
    ]);

    if ($err || !$response) {
        return [
            'success' => false,
            'message' => 'عدم پاسخگویی سرور کاوه‌نگار: ' . ($err ?: "HTTP {$httpCode}")
        ];
    }

    $resData = json_decode($response, true);
    if (!is_array($resData) || !isset($resData['return'])) {
        return [
            'success' => false,
            'message' => 'پاسخ نامعتبر از وب‌سرویس: ' . mb_substr($response, 0, 150)
        ];
    }

    $status = (int)($resData['return']['status'] ?? 0);
    if ($status === 200 && isset($resData['entries'])) {
        $e = $resData['entries'];
        return [
            'success'       => true,
            'remain_credit' => (int)($e['remaincredit'] ?? 0),
            'expire_date'   => !empty($e['expiredate']) ? date('Y/m/d H:i', (int)$e['expiredate']) : null,
            'account_type'  => (string)($e['type'] ?? 'اعتباری'),
            'message'       => 'اطلاعات حساب کاوه‌نگار با موفقیت دریافت گردید.'
        ];
    }

    return [
        'success'    => false,
        'status_code'=> $status,
        'message'    => getKavenegarErrorMessage($status)
    ];
}

/**
 * ثبت رکورد پیامک در جدول دفترکل لاگ پیامک‌ها (sms_logs)
 */
function logSmsRecord(
    PDO $pdo,
    ?int $userId,
    string $receptor,
    ?string $sender,
    string $message,
    string $type = 'simple',
    ?string $template = null,
    ?string $token = null,
    ?string $messageId = null,
    string $status = 'queued',
    ?int $cost = null,
    ?string $errorMessage = null
): ?int {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO sms_logs 
            (user_id, receptor, sender, message, type, template, token, kavenegar_message_id, status, cost, error_message, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $userId,
            $receptor,
            $sender,
            $message,
            $type,
            $template,
            $token,
            $messageId,
            $status,
            $cost,
            $errorMessage
        ]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        coreIncident($pdo, 'sms.log', $e);
        return null;
    }
}

function refreshKavenegarDelivery(PDO $pdo, ?int $onlyLogId = null): bool
{
    $apiKey = trim(getSystemSetting($pdo, 'kavenegar_api_key', ''));
    if ($apiKey === '') {
        return false;
    }
    $scope = $onlyLogId === null
        ? 's.created_at >= DATE_SUB(NOW(), INTERVAL 48 HOUR)
            AND (c.checked_at IS NULL OR c.checked_at <= DATE_SUB(NOW(), INTERVAL 15 MINUTE))'
        : 's.id = ? AND (c.checked_at IS NULL OR c.checked_at <= DATE_SUB(NOW(), INTERVAL 1 MINUTE))';
    $query = $pdo->prepare("SELECT s.id, s.kavenegar_message_id
        FROM sms_logs s LEFT JOIN sms_delivery_checks c ON c.log_id = s.id
        WHERE s.status IN ('sent', 'queued') AND s.kavenegar_message_id IS NOT NULL
            AND {$scope}
        ORDER BY c.checked_at, s.id LIMIT 200");
    $query->execute($onlyLogId === null ? [] : [$onlyLogId]);
    $ids = [];
    foreach ($query as $row) {
        $messageId = (string)$row['kavenegar_message_id'];
        if (ctype_digit($messageId)) {
            $ids[$messageId][] = $row['id'];
        }
    }
    if (!$ids) {
        return false;
    }
    $url = 'https://api.kavenegar.com/v1/' . rawurlencode($apiKey) . '/sms/status.json?'
        . http_build_query(['messageid' => implode(',', array_keys($ids))]);
    [$body, , $httpStatus] = CoreExternalTransport::http($url, [CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5]);
    $response = $body === false ? null : json_decode($body, true);
    if ($httpStatus !== 200 || (int)($response['return']['status'] ?? 0) !== 200 || !is_array($response['entries'] ?? null)) {
        error_log('Kavenegar delivery lookup unavailable');
        return false;
    }

    $record = $pdo->prepare('INSERT INTO sms_delivery_checks (log_id, checked_at) VALUES (?, NOW())
        ON DUPLICATE KEY UPDATE checked_at = NOW()');
    foreach ($ids as $logs) {
        foreach ($logs as $logId) {
            $record->execute([$logId]);
        }
    }
    $update = $pdo->prepare("UPDATE sms_logs SET status = ? WHERE id = ? AND status IN ('sent', 'queued')");
    $found = false;
    foreach ($response['entries'] as $entry) {
        $logs = $ids[(string)($entry['messageid'] ?? '')] ?? [];
        if (!$logs) {
            continue;
        }
        $found = true;
        $status = match ((int)($entry['status'] ?? 0)) {
            4, 5 => 'sent',
            6, 11, 13, 14 => 'undelivered',
            10 => 'delivered',
            default => null,
        };
        if ($status === null) {
            continue;
        }
        foreach ($logs as $logId) {
            $update->execute([$status, $logId]);
        }
    }
    return $found;
}
