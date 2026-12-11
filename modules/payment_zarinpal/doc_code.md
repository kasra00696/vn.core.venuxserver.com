# 💻 مستندات فنی و ساختار کدهای ماژول پرداخت زرین‌پال (Code Architecture)

این سند معماری فنی، ساختار توابع، جداول پایگاه داده و استانداردهای پیاده‌سازی شده در ماژول `payment_zarinpal` را تشریح می‌کند.

---

### ۱. ساختار فایل‌های ماژول

```
modules/payment_zarinpal/
├── module.json         # فایل متادیتا، پرمیشن‌ها و رجیستری منوی سایدبار
├── doc_usage.md        # مستندات کامل نحوه اتصال و پارامترهای API
├── doc_code.md         # مستندات فنی حاضر (تشریح کدها و الگوریتم‌ها)
├── service.php         # کدهای ارتباط با درگاه REST v4 زرین‌پال و توابع شبیه‌ساز
└── hooks.php           # شنونده‌های رویدادهای ماژولار (Hooks)
```

---

### ۲. جداول پایگاه داده متناظر

#### جدول فاکتورهای ۱۰ دقیقه‌ای (`invoices`):
```sql
CREATE TABLE IF NOT EXISTS `invoices` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `invoice_num` VARCHAR(64) NOT NULL UNIQUE,       -- شماره یکتا (مثال: INV-20261113153000-8421)
  `user_id` BIGINT UNSIGNED NULL,                   -- شناسه کاربر در جدول users
  `client_id` VARCHAR(64) NOT NULL DEFAULT 'core',  -- شناسه سرویس مبدا یا wallet_topup
  `client_order_id` VARCHAR(64) NULL,               -- شناسه سفارش پذیرنده
  `amount_irr` BIGINT UNSIGNED NOT NULL,            -- مبلغ به ریال
  `description` VARCHAR(255) NOT NULL,              -- شرح فاکتور
  `callback_url` TEXT NOT NULL,                     -- آدرس بازگشت پذیرنده
  `authority` VARCHAR(64) NULL,                     -- کد Authority دریافتی از زرین‌پال
  `status` ENUM('pending', 'paid', 'expired', 'failed', 'canceled') NOT NULL DEFAULT 'pending',
  `payment_ref_id` VARCHAR(64) NULL,                -- کد رهگیری شاپرک
  `card_pan` VARCHAR(32) NULL,                      -- شماره کارت ماسک‌شده (مثلاً 502229******1234)
  `expires_at` DATETIME NOT NULL,                   -- زمان دقیق انقضا (NOW() + 600s)
  `paid_at` DATETIME NULL,                          -- زمان ثبت تاییدیه پرداخت
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_invoices_num` (`invoice_num`),
  INDEX `idx_invoices_authority` (`authority`),
  INDEX `idx_invoices_expires` (`expires_at`),
  INDEX `idx_invoices_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

### ۳. تشریح توابع کلیدی در `service.php`

#### الف) تابع `requestZarinPalPayment`
- **هدف:** ارسال درخواست صدور شناسه پرداخت به وب‌سرویس رسمی REST v4 زرین‌پال (`/pg/v4/payment/request.json`).
- **تبدیل ارز:** مبلغ فاکتور که در دیتابیس هسته به **ریال** ذخیره می‌شود، در این تابع به **تومان (IRT)** تبدیل و به زرین‌پال ارسال می‌گردد:  
  `$amountToman = (int)ceil($amountIrr / 10);`
- **حداقل مبلغ:** اعتبارسنجی شاپرک با حداقل ۱,۰۰۰ تومان (۱۰,۰۰۰ ریال).
- **پالایش ورودی‌ها:** بررسی دقیق فرمت موبایل (`09[0-9]{9}`) و ایمیل معتبر جهت جلوگیری از خطای ولیدیشن زرین‌پال.
- **خروجی:** برگرداندن شناسه ۳۶ کاراکتری `authority` و تولید آدرس مستقیم هدایت مشتری به درگاه شاپرک:  
  `https://payment.zarinpal.com/pg/StartPay/{Authority}`

#### ب) تابع `verifyZarinPalPayment`
- **هدف:** اعتبارسنجی قطعی تراکنش در درگاه پس از بازگشت مشتری (`/pg/v4/payment/verify.json`).
- **کدهای پاسخ شاپرک:**
  - `code = 100`: تراکنش با موفقیت انجام شد و اولین بار است که اعتبارسنجی می‌شود.
  - `code = 101`: تراکنش قبلاً با موفقیت تایید شده است (جلوگیری از پرداخت مجدد / Double Spending).
- **اطلاعات استخراجی:** کد رهگیری بانکی `ref_id`، شماره کارت ماسک‌شده `card_pan` و هش کارت `card_hash`.

#### ج) تابع `getZarinPalErrorMessage`
- دیکشنری جامع تمامی کدهای خطای وب‌سرویس زرین‌پال (مانند `-9`, `-10`, `-11`, `-31`, `-51`, `-54`) و ترجمه آن‌ها به پیام‌های کاملاً واضح فارسی جهت راهنمایی مدیر و کاربر.

---

### ۴. تدابیر امنیتی و پایداری در تراکنش‌ها

1. **مدت زمان انقضای سخت‌گیرانه (Time-Limit):**  
   فیلد `expires_at` در زمان ساخت روی `time() + 600` ثانیه تنظیم می‌شود. در صورت مراجعه مشتری بعد از این زمان، هم در `pay.php` و هم در `callback_zarinpal.php` وضعیت فاکتور به `expired` تغییر کرده و با پارامتر `status=expired` مشتری به سایت مبدا بازگردانده می‌شود.
2. **عدم اجرای DDL درون تراکنش (Implicit Commit Protection):**  
   دستورات تغییر ساختار جدول (`ALTER TABLE`) خارج از تراکنش‌های PDO اجرا می‌شوند تا مانع از بسته شدن خودکار تراکنش و بروز خطای `no active transaction` شوند.
3. **سازگاری با انواع کلاینت‌ها (Generic Client ID):**  
   ستون `service_source` در جدول تراکنش‌ها از نوع `VARCHAR(64)` است و به پذیرنده‌های مختلف اجازه می‌دهد شناسه‌های دلخواه خود را ثبت کنند. در صورت شارژ کیف پول (`client_id = 'wallet_topup'`) بالانس کاربر در جدول `wallets` افزایش یافته و در صورت خرید کالا، تراکنش از نوع `service_purchase` ثبت می‌شود.
