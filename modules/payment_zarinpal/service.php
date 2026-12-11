<?php
/**
 * Venux Core - Module: Payment ZarinPal Service Engine
 * وب‌سرویس REST v4 درگاه شاپرک زرین‌پال و مدیریت فاکتورها
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once dirname(dirname(__DIR__)) . '/config/database.php';

/**
 * ترجمه رسمی تمامی کدهای خطای وب‌سرویس زرین‌پال به فارسی
 */
function getZarinPalErrorMessage(int $code): string
{
    $map = [
        -9  => 'خطای اعتبارسنجی مقادیر ارسالی (مبلغ، مرچنت یا شماره تماس نامعتبر است)',
        -10 => 'آی‌پی سرور یا مرچنت کد (Merchant ID) پذیرنده در زرین‌پال تایید نشده است',
        -11 => 'مرچنت کد غیرفعال است؛ وضعیت درگاه را در پنل my.zarinpal.com بررسی فرمایید',
        -12 => 'تلاش بیش از حد در بازه زمانی کوتاه (محدودیت Rate Limit زرین‌پال)',
        -15 => 'درگاه پرداخت شما به علت نقض قوانین به حالت تعلیق درآمده است',
        -16 => 'سطح تایید پذیرنده در زرین‌پال پایین‌تر از سطح نقره‌ای یا تجاری است',
        -30 => 'پذیرنده اجازه دسترسی به سرویس تسویه اشتراکی را ندارد',
        -31 => 'حساب بانکی (شبا) تسویه پذیرنده در زرین‌پال هنوز تایید نشده است',
        -50 => 'مبلغ پرداخت‌شده با مقدار فاکتور همخوانی ندارد',
        -51 => 'تراکنش ناموفق بود یا توسط پرداخت‌کننده در درگاه شاپرک لغو شد',
        -52 => 'خطای غیرمنتظره در سرورهای مرکزی درگاه زرین‌پال رخ داده است',
        -53 => 'اتوریتی پرداخت متعلق به این مرچنت کد نیست',
        -54 => 'کد اتوریتی (Authority) نامعتبر است یا منقضی شده است',
        100 => 'تراکنش با موفقیت انجام شد',
        101 => 'تراکنش قبلاً با موفقیت اعتبارسنجی و تایید شده است'
    ];
    return $map[$code] ?? "کد خطای زرین‌پال: {$code}";
}

/**
 * ارسال درخواست پرداخت به زرین‌پال و صدور شناسه پرداخت Authority
 */
function requestZarinPalPayment(
    string $merchantId,
    int $amountIrr,
    string $description,
    string $callbackUrl,
    bool $isSandbox = false,
    ?string $email = null,
    ?string $mobile = null
): array {
    $merchantId = trim($merchantId);
    if (empty($merchantId)) {
        return [
            'success' => false,
            'message' => 'کد پذیرنده زرین‌پال (Merchant ID) در تنظیمات هسته ونوکس ثبت نشده است.'
        ];
    }

    $amountToman = intdiv($amountIrr, 10) + (int)($amountIrr % 10 > 0);
    if ($amountToman < 1000) {
        $amountToman = 1000;
    }

    $cleanMobile = null;
    if ($mobile) {
        $m = preg_replace('/[^0-9]/', '', $mobile);
        if (preg_match('/^09[0-9]{9}$/', $m)) {
            $cleanMobile = $m;
        }
    }

    $cleanEmail = null;
    if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $cleanEmail = $email;
    }

    $desc = mb_substr(trim($description), 0, 250, 'UTF-8');
    if (mb_strlen($desc, 'UTF-8') < 3) {
        $desc = "خرید فاکتور از اکوسیستم ونوکس سرور";
    }

    $url = $isSandbox 
        ? 'https://sandbox.zarinpal.com/pg/v4/payment/request.json'
        : 'https://payment.zarinpal.com/pg/v4/payment/request.json';

    $payload = [
        'merchant_id'  => $merchantId,
        'amount'       => $amountToman,
        'currency'     => 'IRT',
        'description'  => $desc,
        'callback_url' => $callbackUrl,
        'metadata'     => array_filter([
            'mobile' => $cleanMobile,
            'email'  => $cleanEmail
        ])
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_USERAGENT      => 'VenuxCore/2.0 (+https://venuxserver.com)',
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err || !$response) {
        return [
            'success' => false,
            'message' => 'خطا در برقراری اتصال به سرور درگاه زرین‌پال: ' . ($err ?: "پاسخی از درگاه دریافت نشد (HTTP {$httpCode})")
        ];
    }

    $resData = json_decode($response, true);
    if (!$resData || !is_array($resData)) {
        return [
            'success' => false,
            'message' => 'پاسخ نامعتبر از سرور زرین‌پال دریافت شد: ' . mb_substr($response, 0, 200)
        ];
    }

    if (!empty($resData['data']['authority']) && ($resData['data']['code'] ?? 0) == 100) {
        $auth = $resData['data']['authority'];
        $gatewayBase = $isSandbox 
            ? 'https://sandbox.zarinpal.com/pg/StartPay/'
            : 'https://payment.zarinpal.com/pg/StartPay/';

        return [
            'success'      => true,
            'is_sandbox'   => $isSandbox,
            'authority'    => $auth,
            'payment_url'  => $gatewayBase . $auth,
            'zaringate_url'=> $gatewayBase . $auth . '/ZarinGate',
            'message'      => 'شناسه پرداخت رسمی زرین‌پال صادر گردید.'
        ];
    }

    $errCode = $resData['errors']['code'] ?? -1;
    $errMsg  = $resData['errors']['message'] ?? getZarinPalErrorMessage((int)$errCode);

    if (!empty($resData['errors']['validations']) && is_array($resData['errors']['validations'])) {
        $valMessages = [];
        foreach ($resData['errors']['validations'] as $v) {
            $valMessages[] = is_array($v) ? ($v['message'] ?? implode(', ', $v)) : (string)$v;
        }
        if ($valMessages) {
            $errMsg .= ' (' . implode(' - ', $valMessages) . ')';
        }
    }

    return [
        'success'    => false,
        'error_code' => $errCode,
        'message'    => "خطای زرین‌پال ({$errCode}): {$errMsg}"
    ];
}

/**
 * اعتبارسنجی تراکنش پرداخت زرین‌پال در مرحله بازگشت (Verify)
 */
function verifyZarinPalPayment(
    string $merchantId,
    int $amountIrr,
    string $authority,
    bool $isSandbox = false
): array {
    $amountToman = intdiv($amountIrr, 10) + (int)($amountIrr % 10 > 0);
    if ($amountToman < 1000) {
        $amountToman = 1000;
    }
    $merchantId = trim($merchantId);

    $url = $isSandbox 
        ? 'https://sandbox.zarinpal.com/pg/v4/payment/verify.json'
        : 'https://payment.zarinpal.com/pg/v4/payment/verify.json';

    $payload = [
        'merchant_id' => $merchantId,
        'amount'      => $amountToman,
        'authority'   => $authority
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_USERAGENT      => 'VenuxCore/2.0 (+https://venuxserver.com)',
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json'
        ],
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err || !$response) {
        return [
            'success' => false,
            'message' => 'ارتباط با سرور اعتبارسنجی زرین‌پال برقرار نشد: ' . ($err ?: "عدم پاسخ (HTTP {$httpCode})")
        ];
    }

    $resData = json_decode($response, true);
    if (!$resData || !is_array($resData)) {
        return [
            'success' => false,
            'message' => 'پاسخ نامعتبر از سرور اعتبارسنجی زرین‌پال: ' . mb_substr($response, 0, 200)
        ];
    }

    $code = $resData['data']['code'] ?? 0;

    if (in_array($code, [100, 101])) {
        return [
            'success'   => true,
            'code'      => $code,
            'ref_id'    => (string)($resData['data']['ref_id'] ?? ''),
            'card_pan'  => $resData['data']['card_pan'] ?? null,
            'card_hash' => $resData['data']['card_hash'] ?? null,
            'fee'       => $resData['data']['fee'] ?? null,
            'message'   => ($code === 101) ? 'تراکنش قبلاً اعتبارسنجی و ثبت گردیده است.' : 'تراکنش با موفقیت در شاپرک تایید شد.'
        ];
    }

    $errCode = $resData['errors']['code'] ?? $code;
    $errMsg  = $resData['errors']['message'] ?? getZarinPalErrorMessage((int)$errCode);
    return [
        'success'    => false,
        'error_code' => $errCode,
        'message'    => "خطای اعتبارسنجی زرین‌پال ({$errCode}): {$errMsg}"
    ];
}
