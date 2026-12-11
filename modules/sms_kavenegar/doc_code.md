# 💻 مستندات فنی و ساختار کدهای ماژول پیامک کاوه‌نگار (Code Architecture)

این سند معماری فنی، ساختار توابع و جدول ذخیره‌سازی لاگ‌های ماژول `sms_kavenegar` را تشریح می‌کند.

---

### ۱. ساختار فایل‌های ماژول

```
modules/sms_kavenegar/
├── module.json         # متادیتای ماژول، دسترسی‌ها و رجیستری منوی سایدبار
├── doc_usage.md        # راهنمای کامل نحوه ارسال پیامک و پارامترهای API
├── doc_code.md         # مستندات معماری کد حاضر
├── service.php         # کدهای ارتباط با وب‌سرویس REST کاوه‌نگار و توابع کمکی
└── hooks.php           # شنونده رویداد تایید پرداخت جهت ارسال خودکار پیامک رسید
```

---

### ۲. جدول دیتابیس لاگ‌های پیامک (`sms_logs`)

```sql
CREATE TABLE IF NOT EXISTS `sms_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NULL,                           -- شناسه کاربر دریافت‌کننده در جدول users
  `receptor` VARCHAR(20) NOT NULL,                          -- شماره موبایل گیرنده (09xxxxxxxxx)
  `sender` VARCHAR(50) NULL,                                -- خط فرستنده یا 'Lookup Service'
  `message` TEXT NOT NULL,                                  -- متن پیام یا جزئیات الگوی ارسالی
  `type` VARCHAR(30) NOT NULL DEFAULT 'simple',             -- نوع: 'simple', 'lookup', 'system_alert'
  `template` VARCHAR(100) NULL,                             -- نام الگوی کاوه‌نگار در متد lookup
  `token` VARCHAR(100) NULL,                                -- توکن پارامتر ۱ الگو
  `kavenegar_message_id` VARCHAR(50) NULL,                  -- شناسه یکتای پیام در سرور کاوه‌نگار
  `status` VARCHAR(30) NOT NULL DEFAULT 'queued',           -- وضعیت: queued, sent, delivered, failed
  `cost` INT NULL,                                          -- هزینه کسرشده به ریال
  `error_message` TEXT NULL,                                -- شرح خطای کاوه‌نگار در صورت بروز خطا
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sms_receptor` (`receptor`),
  INDEX `idx_sms_user_id` (`user_id`),
  INDEX `idx_sms_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

### ۳. تشریح توابع کلیدی در `service.php`

#### الف) تابع `kavenegarNormalizePhone`
- تبدیل ارقام فارسی و عربی به انگلیسی
- تبدیل پیش‌شماره‌های `+98`, `0098`, `98` به فرمت استاندارد ۱۱ رقمی ایرانی `09xxxxxxxxx`
- فیلتر کردن رشته‌های غیر معتبر با عبارت منظم `/^09[0-9]{9}$/`

#### ب) تابع `sendKavenegarSms`
- ارسال درخواست `POST` به اندپوینت `https://api.kavenegar.com/v1/{API-KEY}/sms/send.json`
- مدیریت خطاهای cURL و کدهای وضعیت HTTP
- ثبت خودکار رکورد در جدول `sms_logs` (هم در حالت موفقیت و هم در حالت شکست)

#### ج) تابع `sendKavenegarLookup`
- ارسال درخواست به اندپوینت اعتبارسنجی `https://api.kavenegar.com/v1/{API-KEY}/verify/lookup.json`
- جایگزینی اتوماتیک فاصله‌ها (Space) در توکن‌ها با کاراکتر `_` طبق دستورالعمل وب‌سرویس کاوه‌نگار
- عبور بدون تاخیر از فیلتر بلک‌لیست مخابرات

#### د) تابع `getKavenegarAccountInfo`
- استعلام موجودی ریالی و تاریخ انقضا از `account/info.json`
- نمایش مانده حساب در داشبورد ادمین

---

### ۴. سیستم رویدادها و هوک‌ها (`hooks.php`)

این ماژول به رویداد `on_payment_success` که توسط هسته و ماژول پرداخت شلیک می‌شود گوش می‌دهد. به محض اینکه مشتری فاکتوری را پرداخت کند، هوک اجرا شده و اگر تنظیم `sms_notify_payment` فعال باشد، پیامک تایید با اطلاعات فاکتور، مبلغ و شناسه رهگیری شاپرک به شماره کاربر ارسال می‌گردد.
