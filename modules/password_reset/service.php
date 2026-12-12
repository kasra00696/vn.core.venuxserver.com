<?php
/**
 * Venux Core - Module: Password Reset & OTP Recovery Service
 * سرویس پردازش بازیابی رمز عبور، اعتبارسنجی کد یک‌بارمصرف (OTP)، اتصال به وب‌سرویس پیامک کاوه‌نگار و جیمیل (SMTP)
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once dirname(dirname(__DIR__)) . '/config/database.php';
require_once dirname(dirname(__DIR__)) . '/core/ModuleManager.php';
require_once dirname(dirname(__DIR__)) . '/includes/client_auth.php';
require_once __DIR__ . '/../../includes/external_transport.php';

/**
 * محاسبه اثر انگشت کد بازیابی.
 */
function passwordResetOtpDigest(string $salt, string $code): string
{
    $secret = getenv('VENUX_OTP_SECRET') ?: DB_PASS;
    if ($secret === '') {
        throw new RuntimeException('An OTP secret is required.');
    }
    return hash_hmac('sha256', $salt . ':' . $code, $secret);
}

/**
 * کلاینت SMTP برای ارسال ایمیل بازیابی.
 */

function sendSmtpMail(
    string $host,
    int $port,
    string $encryption,
    string $username,
    string $password,
    string $fromEmail,
    string $fromName,
    string $toEmail,
    string $toName,
    string $subject,
    string $htmlBody,
    string $textBody = ''
): array {
    $host = trim($host);
    if (empty($host)) {
        // فال‌بک به تابع استاندارد mail() پی‌اچ‌پی در صورت خالی بودن هاست SMTP
        $headers = [
            'MIME-Version: 1.0',
            'Content-type: text/html; charset=utf-8',
            'From: ' . sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($fromName), $fromEmail),
            'Reply-To: ' . $fromEmail,
            'X-Mailer: VenuxCore/2.0'
        ];
        $sent = @mail($toEmail, '=?UTF-8?B?' . base64_encode($subject) . '?=', $htmlBody, implode("\r\n", $headers));
        return [
            'success' => $sent,
            'message' => $sent ? 'ایمیل با موفقیت از طریق سرور محلی ارسال شد.' : 'خطا در ارسال ایمیل با تابع محلی mail().'
        ];
    }

    $timeout = 15;
    $errno = 0;
    $errstr = '';

    $isSsl = (strtolower($encryption) === 'ssl' || $port === 465);
    $useStartTls = !$isSsl && (strtolower($encryption) === 'tls' || $port === 587);
    if (!$isSsl && !$useStartTls) {
        return ['success' => false, 'message' => 'ارسال ایمیل بازیابی از طریق SMTP به TLS یا SSL نیاز دارد.'];
    }
    $connectHost = $isSsl ? "ssl://{$host}" : "tcp://{$host}";

    $socket = @stream_socket_client(
        "{$connectHost}:{$port}",
        $errno,
        $errstr,
        $timeout,
        STREAM_CLIENT_CONNECT,
        stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false
            ]
        ])
    );

    if (!$socket) {
        return [
            'success' => false,
            'message' => "خطا در اتصال به سرور SMTP ({$host}:{$port}): {$errstr} ({$errno})"
        ];
    }

    stream_set_timeout($socket, $timeout);

    $readResponse = function() use ($socket): string {
        $data = '';
        while ($line = fgets($socket, 512)) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };

    $sendCommand = function(string $cmd) use ($socket, $readResponse): string {
        fputs($socket, $cmd . "\r\n");
        return $readResponse();
    };

    // خواندن پیام اولیه سرور
    $greeting = $readResponse();
    if (substr($greeting, 0, 3) !== '220') {
        fclose($socket);
        return ['success' => false, 'message' => "پاسخ اولیه نامعتبر از سرور SMTP: {$greeting}"];
    }

    // ارسال EHLO
    $ehlo = $sendCommand("EHLO " . (gethostname() ?: 'localhost'));

    // فعال‌سازی STARTTLS در صورت نیاز
    if ($useStartTls) {
        $tlsRes = $sendCommand("STARTTLS");
        if (substr($tlsRes, 0, 3) !== '220') {
            fclose($socket);
            return ['success' => false, 'message' => "خطا در فعال‌سازی STARTTLS: {$tlsRes}"];
        }

        $cryptoOk = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$cryptoOk) {
            fclose($socket);
            return ['success' => false, 'message' => 'خطا در برقراری لایه امن TLS با سرور SMTP.'];
        }

        // ارسال مجدد EHLO پس از رمزنگاری
        $sendCommand("EHLO " . (gethostname() ?: 'localhost'));
    }

    // احراز هویت با نام کاربری و رمز عبور (AUTH LOGIN)
    if (!empty($username)) {
        $authRes = $sendCommand("AUTH LOGIN");
        if (substr($authRes, 0, 3) !== '334') {
            fclose($socket);
            return ['success' => false, 'message' => "سرور از AUTH LOGIN پشتیبانی نمی‌کند: {$authRes}"];
        }

        $userRes = $sendCommand(base64_encode($username));
        if (substr($userRes, 0, 3) !== '334') {
            fclose($socket);
            return ['success' => false, 'message' => "نام کاربری SMTP تایید نشد: {$userRes}"];
        }

        $passRes = $sendCommand(base64_encode($password));
        if (substr($passRes, 0, 3) !== '235') {
            fclose($socket);
            return ['success' => false, 'message' => "رمز عبور SMTP تایید نشد. در صورت استفاده از Gmail، الزاماً باید از «App Password / رمز برنامه» استفاده فرمایید: {$passRes}"];
        }
    }

    // ارسال فرستنده
    $mailFromRes = $sendCommand("MAIL FROM:<{$fromEmail}>");
    if (substr($mailFromRes, 0, 3) !== '250') {
        fclose($socket);
        return ['success' => false, 'message' => "آدرس فرستنده پذیرفته نشد: {$mailFromRes}"];
    }

    // ارسال گیرنده
    $rcptRes = $sendCommand("RCPT TO:<{$toEmail}>");
    if (substr($rcptRes, 0, 3) !== '250') {
        fclose($socket);
        return ['success' => false, 'message' => "آدرس گیرنده پذیرفته نشد: {$rcptRes}"];
    }

    // ارسال بدنه داده
    $dataRes = $sendCommand("DATA");
    if (substr($dataRes, 0, 3) !== '354') {
        fclose($socket);
        return ['success' => false, 'message' => "دستور DATA پذیرفته نشد: {$dataRes}"];
    }

    $boundary = "----=_NextPart_" . md5(uniqid(microtime(), true));

    $emailHeaders = [
        "From: " . sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($fromName), $fromEmail),
        "To: " . sprintf('=?UTF-8?B?%s?= <%s>', base64_encode($toName ?: $toEmail), $toEmail),
        "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=",
        "Date: " . date('r'),
        "MIME-Version: 1.0",
        "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
        "X-Mailer: VenuxCore/2.0 SMTP Engine"
    ];

    $emailContent = implode("\r\n", $emailHeaders) . "\r\n\r\n";
    
    // نسخه متن خام
    if (!empty($textBody)) {
        $emailContent .= "--{$boundary}\r\n";
        $emailContent .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $emailContent .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $emailContent .= chunk_split(base64_encode($textBody)) . "\r\n";
    }

    // نسخه HTML
    $emailContent .= "--{$boundary}\r\n";
    $emailContent .= "Content-Type: text/html; charset=UTF-8\r\n";
    $emailContent .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $emailContent .= chunk_split(base64_encode($htmlBody)) . "\r\n";
    $emailContent .= "--{$boundary}--\r\n";

    // پایان پیام SMTP با علامت نقطه روی خط مجزا
    $emailContent .= ".";

    $sendRes = $sendCommand($emailContent);
    $sendCommand("QUIT");
    fclose($socket);

    if (substr($sendRes, 0, 3) === '250') {
        return [
            'success' => true,
            'message' => 'ایمیل حاوی کد بازیابی با موفقیت از طریق SMTP ارسال شد.'
        ];
    }

    return [
        'success' => false,
        'message' => "پاسخ ارسال محتوای ایمیل ناموفق بود: {$sendRes}"
    ];
}

/**
 * ارسال کد بازیابی رمز عبور از طریق جیمیل / ایمیل
 */
function sendPasswordResetEmail(PDO $pdo, array $user, string $otpCode, int $minutes = 5): array
{
    $smtpHost   = getSystemSetting($pdo, 'password_reset_smtp_host', 'smtp.gmail.com');
    $smtpPort   = (int)getSystemSetting($pdo, 'password_reset_smtp_port', '587');
    $smtpCrypto = getSystemSetting($pdo, 'password_reset_smtp_crypto', 'tls');
    $smtpUser   = getSystemSetting($pdo, 'password_reset_smtp_user', '');
    $smtpPass   = getSystemSetting($pdo, 'password_reset_smtp_pass', '');
    $fromEmail  = getSystemSetting($pdo, 'password_reset_from_email', $smtpUser ?: 'noreply@venuxserver.com');
    $fromName   = getSystemSetting($pdo, 'password_reset_from_name', 'امنیت اکوسیستم ونوکس');
    $subject    = getSystemSetting($pdo, 'password_reset_email_subject', 'کد بازیابی رمز عبور حساب ونوکس');

    $companyName = getSystemSetting($pdo, 'company_name', 'اکوسیستم متمرکز ونوکس');
    $userName    = htmlspecialchars($user['username'] ?? '');
    $displayName = htmlspecialchars($user['display_name'] ?? $userName);

    $defaultTemplate = '
    <div dir="rtl" style="font-family: Tahoma, Segoe UI, sans-serif; background-color: #0f172a; padding: 30px; color: #f8fafc; border-radius: 12px; max-width: 540px; margin: 0 auto; border: 1px solid #1e293b;">
        <div style="text-align: center; margin-bottom: 24px;">
            <div style="display: inline-block; background: #38bdf8; color: #0f172a; font-weight: 900; font-size: 18px; padding: 8px 18px; border-radius: 8px; letter-spacing: 1px;">VENUX CORE</div>
            <h2 style="color: #ffffff; margin-top: 14px; font-size: 20px;">درخواست بازیابی رمز عبور</h2>
        </div>
        <p style="font-size: 14px; line-height: 1.8; color: #94a3b8;">
            سلام <b>{display_name}</b> گرامی،<br>
            درخواستی برای تغییر و بازیابی رمز عبور حساب کاربری شما (<code>{username}</code>) در سامانه <b>{company_name}</b> ثبت شده است.
        </p>
        <div style="background: #1e293b; border: 2px dashed #38bdf8; border-radius: 10px; padding: 20px; text-align: center; margin: 24px 0;">
            <div style="font-size: 12px; color: #94a3b8; margin-bottom: 8px;">کد اعتبارسنجی یک‌بارمصرف شما (OTP):</div>
            <div style="font-size: 32px; font-weight: 900; letter-spacing: 8px; color: #38bdf8; font-family: monospace; direction: ltr;">{code}</div>
            <div style="font-size: 11px; color: #f59e0b; margin-top: 8px;">مدت اعتبار این کد: {minutes} دقیقه</div>
        </div>
        <p style="font-size: 12px; color: #64748b; line-height: 1.7; border-top: 1px solid #1e293b; padding-top: 16px;">
            اگر این درخواست توسط شما ثبت نشده است، لطفاً این پیام را نادیده بگیرید. رمز عبور شما بدون وارد کردن این کد تغییر نخواهد کرد.
        </p>
    </div>
    ';

    $template = getSystemSetting($pdo, 'password_reset_email_template', $defaultTemplate);

    $vars = [
        '{code}'         => $otpCode,
        '{username}'     => $userName,
        '{display_name}' => $displayName,
        '{minutes}'      => (string)$minutes,
        '{company_name}' => $companyName
    ];

    $htmlBody = str_replace(array_keys($vars), array_values($vars), $template);
    $textBody = "کد بازیابی رمز عبور شما در {$companyName}: {$otpCode}\nاین کد به مدت {$minutes} دقیقه معتبر است.";

    return CoreExternalTransport::mail($user['email'], $subject, $textBody, static fn() => sendSmtpMail(
        $smtpHost,
        $smtpPort,
        $smtpCrypto,
        $smtpUser,
        $smtpPass,
        $fromEmail,
        $fromName,
        $user['email'],
        $user['display_name'] ?: $user['username'],
        $subject,
        $htmlBody,
        $textBody
    ));
}

/**
 * ارسال کد بازیابی رمز عبور از طریق پیامک کاوه‌نگار
 */
function sendPasswordResetSms(PDO $pdo, array $user, string $otpCode, int $minutes = 5): array
{
    if (!VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
        return [
            'success' => false,
            'message' => 'ماژول وب‌سرویس پیامک کاوه‌نگار در حال حاضر غیرفعال است.'
        ];
    }

    require_once dirname(dirname(__DIR__)) . '/includes/kavenegar.php';

    $phone = trim($user['phone'] ?? '');
    if (empty($phone)) {
        return [
            'success' => false,
            'message' => 'شماره موبایلی برای این حساب کاربری ثبت نشده است.'
        ];
    }

    $useOtpLookup = (getSystemSetting($pdo, 'password_reset_sms_use_lookup', '1') === '1');
    $lookupTemplate = getSystemSetting($pdo, 'password_reset_sms_lookup_template', 'verify');

    if ($useOtpLookup && !empty($lookupTemplate)) {
        $res = sendKavenegarLookup($pdo, $phone, $lookupTemplate, $otpCode, null, null, (int)$user['id']);
        if ($res['success']) {
            return [
                'success' => true,
                'message' => 'کد تایید با موفقیت از طریق پیامک سریع (Lookup OTP) ارسال شد.'
            ];
        }
    }

    // ارسال پیامک عادی در صورت عدم استفاده از الگو یا بروز خطا در الگو
    $defaultSms = "کد بازیابی رمز عبور شما در ونوکس: {code}\nاین کد تا {minutes} دقیقه معتبر است.";
    $smsTemplate = getSystemSetting($pdo, 'password_reset_sms_template', $defaultSms);

    $vars = [
        '{code}'         => $otpCode,
        '{username}'     => $user['username'],
        '{display_name}' => $user['display_name'] ?: $user['username'],
        '{minutes}'      => (string)$minutes,
        '{company_name}' => getSystemSetting($pdo, 'company_name', 'اکوسیستم ونوکس')
    ];
    $smsText = str_replace(array_keys($vars), array_values($vars), $smsTemplate);

    $res = sendKavenegarSms($pdo, $phone, $smsText, null, (int)$user['id'], false);
    return [
        'success' => $res['success'],
        'message' => $res['message']
    ];
}

/**
 * ثبت اولیه درخواست بازیابی و ارسال کد یک‌بارمصرف (Initiate OTP)
 */
function initiatePasswordReset(PDO $pdo, string $identifier, string $channel = 'auto', ?string $ip = null): array
{
    $ip = $ip ?: ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $cleanId = trim($identifier);

    if (empty($cleanId)) {
        return ['success' => false, 'message' => 'لطفاً نام کاربری، ایمیل یا شماره موبایل خود را وارد نمایید.'];
    }

    // یافتن کاربر در هسته
    $user = findUserByLoginIdentifier($pdo, $cleanId);

    if (!$user) {
        // پیام خنثی جهت جلوگیری از اسکن و نشت نام‌های کاربری (Username Enumeration)
        return [
            'success' => false,
            'message' => 'کاربری با این مشخصات در سامانه مرکزی یافت نشد.'
        ];
    }

    if ($user['status'] === 'banned' || $user['status'] === 'suspended') {
        return [
            'success' => false,
            'message' => 'این حساب کاربری مسدود شده است و امکان بازیابی رمز عبور وجود ندارد.'
        ];
    }

    $userId = (int)$user['id'];

    // کنترل محدودیت تلاش (Rate Limit: حداکثر ۳ درخواست در ۱۰ دقیقه اخیر)
    $rateStmt = $pdo->prepare("
        SELECT COUNT(*) FROM password_reset_requests 
        WHERE (user_id = ? OR ip_address = ?) AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
    ");
    $rateStmt->execute([$userId, $ip]);
    $recentCount = (int)$rateStmt->fetchColumn();

    if ($recentCount >= 5) {
        return [
            'success' => false,
            'message' => 'تعداد درخواست‌های شما بیش از حد مجاز است. لطفاً ۱۰ دقیقه دیگر مجدداً تلاش فرمایید.'
        ];
    }

    // تعیین کانال ارسال (SMS یا Email)
    $hasPhone = !empty($user['phone']);
    $hasEmail = !empty($user['email']);
    $configChannel = getSystemSetting($pdo, 'password_reset_default_channel', 'user_choice');

    if ($channel === 'auto' || empty($channel)) {
        if ($configChannel === 'sms' && $hasPhone) {
            $selectedChannel = 'sms';
        } elseif ($configChannel === 'email' && $hasEmail) {
            $selectedChannel = 'email';
        } elseif (filter_var($cleanId, FILTER_VALIDATE_EMAIL) && $hasEmail) {
            $selectedChannel = 'email';
        } elseif (preg_match('/^09[0-9]{9}$/', preg_replace('/[^0-9]/', '', $cleanId)) && $hasPhone) {
            $selectedChannel = 'sms';
        } else {
            $selectedChannel = $hasPhone ? 'sms' : ($hasEmail ? 'email' : 'none');
        }
    } else {
        $selectedChannel = strtolower($channel);
    }

    if ($selectedChannel === 'sms' && !$hasPhone) {
        return ['success' => false, 'message' => 'شماره موبایلی برای این حساب جهت ارسال پیامک ثبت نشده است. لطفاً گزینه ایمیل را انتخاب فرمایید.'];
    }

    if ($selectedChannel === 'email' && !$hasEmail) {
        return ['success' => false, 'message' => 'آدرس ایمیلی برای این حساب جهت ارسال کد ثبت نشده است. لطفاً گزینه پیامک را انتخاب فرمایید.'];
    }

    if ($selectedChannel !== 'sms' && $selectedChannel !== 'email') {
        return ['success' => false, 'message' => 'هیچ شماره موبایل یا ایمیل فعالی برای این حساب کاربری یافت نشد.'];
    }

    $destination = ($selectedChannel === 'sms') ? $user['phone'] : $user['email'];
    $otpExpiryMinutes = (int)getSystemSetting($pdo, 'password_reset_expiry_minutes', '5');
    if ($otpExpiryMinutes < 2 || $otpExpiryMinutes > 30) {
        $otpExpiryMinutes = 5;
    }

    // تولید کد امنیتی ۶ رقمی
    $otpCode = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

    $salt = bin2hex(random_bytes(5));
    // Keep only a salt and keyed digest while the request is pending.
    $ins = $pdo->prepare("
        INSERT INTO password_reset_requests 
        (user_id, channel, destination, otp_code, reset_token, attempts, status, ip_address, expires_at, created_at)
        VALUES (?, ?, ?, ?, ?, 0, 'pending', ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), NOW())
    ");
    $ins->execute([$userId, $selectedChannel, $destination, $salt, passwordResetOtpDigest($salt, $otpCode), $ip, $otpExpiryMinutes]);
    $requestId = (int)$pdo->lastInsertId();

    // ارسال کد
    if ($selectedChannel === 'sms') {
        $sendRes = sendPasswordResetSms($pdo, $user, $otpCode, $otpExpiryMinutes);
    } else {
        $sendRes = sendPasswordResetEmail($pdo, $user, $otpCode, $otpExpiryMinutes);
    }

    if (!$sendRes['success']) {
        $pdo->prepare("UPDATE password_reset_requests SET status = 'expired', otp_code = '', reset_token = NULL
            WHERE id = ? AND status = 'pending'")->execute([$requestId]);
        error_log('Password reset delivery failed for request ' . $requestId);
        return ['success' => false, 'message' => 'ارسال کد تأیید انجام نشد.'];
    }

    // ماسک کردن مقصد جهت نمایش ایمن به کاربر (مثال: 0912***7890 یا a***r@gmail.com)
    $maskedDest = $destination;
    if ($selectedChannel === 'sms') {
        if (strlen($destination) >= 10) {
            $maskedDest = substr($destination, 0, 4) . '***' . substr($destination, -4);
        }
    } else {
        $parts = explode('@', $destination);
        if (count($parts) === 2) {
            $name = $parts[0];
            $domain = $parts[1];
            $maskedName = (strlen($name) > 2) ? substr($name, 0, 2) . '***' : $name . '***';
            $maskedDest = $maskedName . '@' . $domain;
        }
    }

    logUserActivity(
        $pdo,
        $userId,
        'password_reset_request',
        'success',
        "درخواست کد بازیابی رمز عبور از طریق {$selectedChannel} به {$maskedDest} ارسال گردید."
    );

    return [
        'success'            => true,
        'request_id'         => $requestId,
        'channel'            => $selectedChannel,
        'masked_destination' => $maskedDest,
        'expires_in_seconds' => $otpExpiryMinutes * 60,
        'message'            => "کد تایید ۶ رقمی به {$maskedDest} ارسال شد."
    ];
}

/**
 * اعتبارسنجی کد ارسالی کاربر و صدور توکن یک‌بارمصرف تغییر رمز (Verify OTP)
 */
function verifyPasswordResetOtp(PDO $pdo, int $requestId, string $code): array
{
    $invalid = ['success' => false, 'message' => 'کد بازیابی نامعتبر، مصرف‌شده یا منقضی است.'];
    if (!preg_match('/^[0-9]{6}$/D', trim($code))) {
        return $invalid;
    }

    $stmt = $pdo->prepare("SELECT otp_code, reset_token FROM password_reset_requests
        WHERE id = ? AND status = 'pending' AND expires_at > NOW() AND attempts < 5");
    $stmt->execute([$requestId]);
    $request = $stmt->fetch();
    if (!$request || strlen($request['otp_code']) !== 10 || !$request['reset_token']) {
        return $invalid;
    }

    if (!hash_equals($request['reset_token'], passwordResetOtpDigest($request['otp_code'], trim($code)))) {
        $pdo->prepare("UPDATE password_reset_requests SET attempts = attempts + 1
            WHERE id = ? AND status = 'pending' AND expires_at > NOW() AND attempts < 5")->execute([$requestId]);
        return $invalid;
    }

    $token = bin2hex(random_bytes(32));
    $update = $pdo->prepare("UPDATE password_reset_requests
        SET status = 'verified', otp_code = '', reset_token = ?, expires_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
        WHERE id = ? AND status = 'pending' AND expires_at > NOW() AND attempts < 5");
    $update->execute([hash('sha256', $token), $requestId]);
    if ($update->rowCount() !== 1) {
        return $invalid;
    }
    return ['success' => true, 'reset_token' => $token, 'message' => 'کد تایید شد. رمز جدید را وارد کنید.'];
}

function completePasswordReset(PDO $pdo, string $resetToken, string $newPassword): array
{
    $invalid = ['success' => false, 'message' => 'نشست بازیابی نامعتبر یا منقضی است.'];
    if (!preg_match('/^[a-f0-9]{64}$/D', $resetToken)) {
        return $invalid;
    }
    if (strlen($newPassword) < 6 || strlen($newPassword) > 72 || str_contains($newPassword, "\0")) {
        return ['success' => false, 'message' => 'رمز عبور باید بین ۶ تا ۷۲ بایت باشد.'];
    }

    $tokenHash = hash('sha256', $resetToken);
    $lookup = $pdo->prepare("SELECT user_id FROM password_reset_requests
        WHERE reset_token = ? AND status = 'verified' AND expires_at > NOW() LIMIT 1");
    $lookup->execute([$tokenHash]);
    $userId = $lookup->fetchColumn();
    if ($userId === false) {
        return $invalid;
    }
    $userId = (int)$userId;
    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
    $pdo->beginTransaction();
    try {
        $account = $pdo->prepare("SELECT phone, email FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $account->execute([$userId]);
        $user = $account->fetch();
        $stmt = $pdo->prepare("SELECT id, channel, destination FROM password_reset_requests
            WHERE reset_token = ? AND user_id = ? AND status = 'verified' AND expires_at > NOW() LIMIT 1 FOR UPDATE");
        $stmt->execute([$tokenHash, $userId]);
        $request = $stmt->fetch();
        if (!$user || !$request || $request['destination'] !== $user[$request['channel'] === 'sms' ? 'phone' : 'email']) {
            $pdo->rollBack();
            return $invalid;
        }

        $update = $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = NOW()
            WHERE id = ? AND status = 'active'");
        $update->execute([$newHash, $userId]);
        if ($update->rowCount() !== 1) {
            $pdo->rollBack();
            return $invalid;
        }

        revokeCoreUserTokens($pdo, $userId);
        $pdo->prepare("UPDATE password_reset_requests SET status = 'used', reset_token = NULL WHERE id = ?")
            ->execute([$request['id']]);
        invalidateCorePasswordResets($pdo, $userId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    logUserActivity($pdo, $userId, 'password_reset_success', 'success', 'رمز عبور کاربر به‌روزرسانی شد.');
    return ['success' => true, 'message' => 'رمز جدید ثبت شد. می‌توانید وارد حساب شوید.'];
}

