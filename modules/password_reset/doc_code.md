# مستندات فنی و ساختار کد ماژول بازیابی رمز عبور (Password Reset Code Architecture)

این سند مرجع فنی و تشریح ساختار سورس‌کدها، پایگاه داده و وب‌سرویس‌های ماژول `password_reset` می‌باشد.

---

## ۱. ساختار فایل‌های ماژول

```
core.venuxserver.com/
├── forgot_password.php                   # روتر اصلی و درگاه API بازیابی رمز عبور
├── control/
│   └── password_reset_settings.php       # کنترل‌پنل مدیریت تنظیمات، قالب‌ها و تست زنده
└── modules/
    └── password_reset/
        ├── module.json                   # متادیتای رجیستری ماژول (نام، آیکون، منو)
        ├── service.php                   # موتور پردازش، سوکت SMTP و ارسال OTP
        ├── doc_usage.md                  # راهنمای کاربری و اتصال به جیمیل
        ├── doc_code.md                   # مستندات معماری و وب‌سرویس
        └── views/
            └── forgot_view.php           # پوسته کاربری چندمرحله‌ای (Step 1 to 4)
```

---

## ۲. ساختار جدول پایگاه داده (`password_reset_requests`)

این جدول کاملاً ایزوله از جداول ۸ گانه هسته بوده و فقط هنگام نصب و لود ماژول ساخته می‌شود:

```sql
CREATE TABLE IF NOT EXISTS `password_reset_requests` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `channel` ENUM('sms', 'email') NOT NULL,
    `destination` VARCHAR(191) NOT NULL,
    `otp_code` VARCHAR(10) NOT NULL,
    `reset_token` VARCHAR(64) NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `status` ENUM('pending', 'verified', 'used', 'expired') NOT NULL DEFAULT 'pending',
    `ip_address` VARCHAR(45) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pwd_user` (`user_id`),
    INDEX `idx_pwd_token` (`reset_token`),
    INDEX `idx_pwd_status` (`status`),
    INDEX `idx_pwd_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## ۳. توابع و متدهای کلیدی در `service.php`

### ۱. کلاینت سوکت `sendSmtpMail(...)`
پیاده‌سازی مستقل کلاینت SMTP مبتنی بر `stream_socket_client` بدون وابستگی به کامپوزر یا کتابخانه‌های خارجی:
* برقراری لایه امن TLS از طریق متد `stream_socket_enable_crypto(..., STREAM_CRYPTO_METHOD_TLS_CLIENT)`.
* ارسال دستورات RFC 5321 شامل `EHLO`, `STARTTLS`, `AUTH LOGIN`, `MAIL FROM`, `RCPT TO`, `DATA`.
* پشتیبانی از پورت‌های تجاری `587` (TLS) و `465` (SSL).

### ۲. تابع `initiatePasswordReset(PDO $pdo, string $identifier, string $channel)`
* یافتن کاربر بر اساس نام کاربری، ایمیل یا شماره تماس.
* محدودیت نرخ درخواست (Rate Limit): حداکثر ۵ درخواست در بازه ۱۰ دقیقه.
* تولید کد امن ۶ رقمی تصادفی با `random_int(100000, 999999)`.
* ماسک کردن مقصد برای حفظ حریم خصوصی در خروجی پاسخ.

### ۳. تابع `verifyPasswordResetOtp(PDO $pdo, int $requestId, string $code)`
* اعتبارسنجی کد ارسالی کاربر.
* شمارش خطاها (`attempts`) تا حداکثر ۵ بار و ابطال در صورت تخلف.
* صدور یک توکن امن ۶۴ کاراکتری هگز (`reset_token`) جهت مرحله نهایی تغییر رمز.

### ۴. تابع `completePasswordReset(PDO $pdo, string $resetToken, string $newPassword)`
* هش کردن رمز عبور جدید با الگوریتم استاندارد `password_hash($newPassword, PASSWORD_BCRYPT)`.
* ابطال کلیه نشست‌ها و توکن‌های فعال قبلی کاربر در جدول `user_tokens` جهت جلوگیری از سرقت نشست.
* ثبت لاگ در تاریخچه امنیتی کاربران (`user_activity_logs`).

---

## ۴. مشخصات وب‌سرویس REST API

### گام اول: درخواست کد تایید
* **URL:** `POST /forgot_password.php?format=json`
* **Payload:**
```json
{
  "action": "request_otp",
  "identifier": "amir_gamer",
  "channel": "sms"
}
```
* **Response (200 OK):**
```json
{
  "success": true,
  "request_id": 14,
  "channel": "sms",
  "masked_destination": "0912***4567",
  "expires_in_seconds": 300,
  "message": "کد تایید ۶ رقمی به 0912***4567 ارسال شد."
}
```

### گام دوم: اعتبارسنجی کد OTP
* **URL:** `POST /forgot_password.php?format=json`
* **Payload:**
```json
{
  "action": "verify_otp",
  "request_id": 14,
  "code": "482915"
}
```
* **Response (200 OK):**
```json
{
  "success": true,
  "reset_token": "a1b2c3d4e5f678901234567890abcdef...",
  "message": "کد تایید با موفقیت احراز شد. اکنون رمز عبور جدید خود را وارد نمایید."
}
```

### گام سوم: اعمال رمز عبور جدید
* **URL:** `POST /forgot_password.php?format=json`
* **Payload:**
```json
{
  "action": "complete_reset",
  "reset_token": "a1b2c3d4e5f678901234567890abcdef...",
  "new_password": "NewSecretPassword123!"
}
```
* **Response (200 OK):**
```json
{
  "success": true,
  "message": "رمز عبور جدید شما با موفقیت ثبت گردید. اکنون می‌توانید وارد حساب کاربری خود شوید."
}
```
