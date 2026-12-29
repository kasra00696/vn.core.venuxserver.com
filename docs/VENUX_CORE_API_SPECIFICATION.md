# کتابچه راهنمای جامع مستندات فنی و APIهای اکوسیستم ونوکس
## Venux Core REST API & Integration Specification v2.0
> **مخاطب سند:** توسعه‌دهندگان نرم‌افزار، مهندسان فرانت‌اند و بک‌اند، و **مدل‌های هوش مصنوعی (AI Agents & LLMs)** جهت یکپارچه‌سازی و درک ساختار وب‌سرویس‌ها بدون ابهام.

---

## خرید محصول و شارژ کیف پول

| عملیات | API کاربر | SYSTEM API |
|---|---|---|
| خرید محصول | بک‌اند سایت سفارش را ایجاد می‌کند | `payments.purchase` |
| شارژ کیف پول | `POST /api/payments.php?action=topup` | `payments.topup` |
| وضعیت فاکتور | `GET /api/payments.php?action=status&invoice_num=INV-...` | `payments.status` |
| فهرست فاکتورها | `GET /api/payments.php?action=list` | `payments.list` |
| موجودی قابل برداشت | `GET /api/wallet.php?action=balance` | `wallet.balance` |
| تاریخچهٔ کیف پول | `POST /api/wallet.php` با `action=transactions` | `wallet.transactions` |

برای API کاربر هدر `Authorization: Bearer <token>` با توکن معمولی Core بفرستید. برای SYSTEM، درخواست JSON را با `Authorization: System <key>` به `POST /api/system.php?resource=payments` بفرستید و اکشن را در بدنه قرار دهید. عملیات کیف پول SYSTEM از `resource=wallet` استفاده می‌کنند. هنگام ساخت پرداخت با کلید مستر، `client_id` سایت و نشانی دقیق ثبت‌شده در `payment_callbacks` همان سایت را بفرستید.

```json
{
  "action": "purchase",
  "client_id": "shop",
  "user_id": 125,
  "order_id": "order-1024",
  "amount_irr": 250000,
  "idempotency_key": "checkout-order-1024",
  "return_url": "https://shop.example.com/payment/return"
}
```

بک‌اند سایت مبلغ سفارش را تعیین می‌کند. در شارژ SYSTEM، `action=topup` را بفرستید و `order_id` را حذف کنید. در شارژ کاربر، `amount_irr` و `idempotency_key` کافی است و مرورگر به کیف پول Core برمی‌گردد. برای بازگشت به سایت متصل، `client_id` و `return_url` دقیق ثبت‌شده برای همان سایت را هم بفرستید. مبلغ باید عدد صحیح ریالی، حداقل ۱۰٬۰۰۰ ریال و مضرب ۱۰ باشد. هدر `Idempotency-Key` می‌تواند جای فیلد بدنه را بگیرد.

پاسخ ساخت پرداخت شامل `invoice_num`، `type`، `order_id`، `status`، `amount_irr`، `expires_at` و `payment_url` است. اگر فاکتور قابل پرداخت باشد، `payment_url` لینک مستقیم زرین‌پال است. پس از پرداخت یا پایان مهلت، مقدار آن تهی است. برای تکرار درخواست از همان کلید و همان اطلاعات استفاده کنید. تغییر اطلاعات با کلید قبلی یا ساخت فاکتور خرید دوم برای همان سفارش با کلید دیگر، پاسخ `409` می‌دهد.

Core پرداخت را با زرین‌پال تأیید و فاکتور را در پنل ثبت می‌کند. برای شارژ، ثبت فاکتور پرداخت‌شده و افزایش موجودی با هم انجام می‌شوند. در بازگشت به سایت، `invoice_num` و `status` و برای خرید `order_id` ارسال می‌شوند. برای تحویل محصول، بک‌اند باید از استعلام معتبر پاسخ `type=purchase` و `status=paid` بگیرد و مبلغ و شمارهٔ سفارش را با سفارش خودش تطبیق دهد. سفارش را یک بار تحویل دهد، حتی اگر بازگشت مرورگر تکرار شود.

استعلام SYSTEM با `invoice_num` یا `order_id` در محدودهٔ سرویس کلید انجام می‌شود. `user_id` در استعلام و فهرست SYSTEM اختیاری است. فهرست از `type=purchase|topup`، `status`، `limit` و `before_id` پشتیبانی می‌کند و `next_before_id` را برای صفحهٔ بعد می‌دهد. مسیرهای قدیمی فاکتور و کیف پول برای دورهٔ انتقال سایت‌ها در دسترس‌اند.

## ۱. معرفی و معماری ارتباطی (System Overview)

اکوسیستم متمرکز **Venux Core** به عنوان فراهم‌کننده هویت (Identity Provider - IdP)، بانک مرکزی کیف پول‌ها، و دروازه مدیریت ماژول‌ها عمل می‌کند. تمامی سرویس‌های اکوسیستم (مانند سرورهای بازی، فروشگاه‌ها، سامانه‌های پشتیبانی و وب‌سایت‌های خارجی) برای احراز هویت، صدور فاکتور و شارژ کیف پول از این هسته استفاده می‌کنند.

### مشخصات پایه اتصال:
* **آدرس پایه در سرور اصلی (Base URL):** `https://core.venuxserver.com`
* **فرمت تبادل داده:** `application/json; charset=utf-8`
* **پروتکل ارتباطی:** HTTPS (TLS 1.2 / 1.3)
* درخواست‌های احراز هویت کاربر می‌توانند از مرورگر ارسال شوند. درخواست‌های دارای اعتبارنامه سرویس باید از سرور پذیرنده ارسال شوند.
* برای احراز هویت کاربر، هدر `Authorization: Bearer <CORE_ACCESS_TOKEN>` را بفرستید.

```
+---------------------+         +---------------------+         +---------------------+
|   سایت / اپلیکیشن    | <=====> |   هسته مرکزی ونوکس   | <=====> |  درگاه بانکی شاپرک  |
|  (Client / TestCore)|  HTTPS  |     (Venux Core)    |  REST   |      (زرین‌پال)      |
+---------------------+         +---------------------+         +---------------------+
```

---

## ۲. هدرهای استاندارد درخواست (Standard HTTP Headers)

برای عملیات کاربر، هدرهای زیر را به‌کار ببرید:

```http
Content-Type: application/json
Accept: application/json
Authorization: Bearer <CORE_ACCESS_TOKEN>
User-Agent: VenuxClient/2.0
```

سرویس‌های ثبت‌شده برای عملیات سروربه‌سرور از `Authorization: Service <client_id>:<key>` استفاده می‌کنند. کلید خام ۳۲ بایت تصادفی با نمایش هگزادسیمال ۶۴ کاراکتری است. مقدار `key_hash` در فایل تنظیمات، SHA-256 رشته هگزادسیمال کلید است.

---

## ۳. فهرست کامل اندپوینت‌های هسته مرکزی (Venux Core Pure APIs)

این اندپوینت‌ها متعلق به **هسته اصلی (Core)** بوده و همواره فعال هستند (بدون وابستگی به هیچ رابط گرافیکی).

### ۳.۱. ثبت‌نام کاربر جدید (User Registration)
* **مسیر (Endpoint):** `POST /api/auth.php?action=register` یا `POST /register.php` (با هدر JSON)
* **توضیحات:** ثبت کاربر در User Hub، ساخت خودکار کیف پول اختصاصی با موجودی صفر ریال، استخراج خودکار آی‌پی، مرورگر و سیستم‌عامل کاربر، و صدور توکن متمرکز.

#### بدنه ورودی (Request Body Schema):
| فیلد | نوع | الزامی؟ | توضیحات |
| :--- | :--- | :--- | :--- |
| `username` | string | بله | نام کاربری یکتا (حداقل ۳ کاراکتر، حروف انگلیسی و عدد) |
| `password` | string | بله | رمز عبور کاربر (حداقل ۶ کاراکتر) |
| `display_name` | string | خیر | نام نمایشی کاربر (پیش‌فرض: همان username) |
| `phone` | string | خیر | شماره موبایل ۱۱ رقمی (مثال: `09123456789`) |
| `email` | string | خیر | آدرس ایمیل معتبر کاربر |

#### نمونه بدنه ارسالی (JSON Request):
```json
{
  "username": "gamer_ali",
  "password": "StrongPassword123!",
  "display_name": "علی رضایی",
  "phone": "09121112233",
  "email": "ali@example.com"
}
```

#### نمونه پاسخ موفق (Success 200 OK):
```json
{
  "success": true,
  "message": "حساب کاربری با موفقیت در هسته مرکزی ایجاد شد.",
  "user": {
    "id": 15,
    "uuid": "4f9b2c1a-8e2d-4f11-9a3b-7e6d5c4b3a21",
    "username": "gamer_ali",
    "display_name": "علی رضایی",
    "phone": "09121112233",
    "email": "ali@example.com",
    "is_verified": 0,
    "status": "active"
  },
  "token_data": {
    "token": "a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "token_type": "bearer",
    "expires_at": "2027-11-13 18:00:00"
  }
}
```

---

### ۳.۲. ورود به حساب کاربری (User Login)
* **مسیر (Endpoint):** `POST /api/auth.php?action=login` یا `POST /user_login.php` (با هدر JSON)
* **توضیحات:** اعتبارسنجی رمز عبور هش‌شده (Bcrypt)، ثبت لاگ نشست امنیتی و صدور توکن دسترسی معتبر ۳۰ روزه.

#### بدنه ورودی (Request Body Schema):
| فیلد | نوع | الزامی؟ | توضیحات |
| :--- | :--- | :--- | :--- |
| `identifier` | string | بله | نام کاربری، ایمیل یا شماره موبایل کاربر |
| `password` | string | بله | رمز عبور کاربر |

#### نمونه بدنه ارسالی:
```json
{
  "identifier": "gamer_ali",
  "password": "StrongPassword123!"
}
```

#### نمونه پاسخ موفق:
```json
{
  "success": true,
  "message": "ورود با موفقیت انجام شد.",
  "user": {
    "id": 15,
    "uuid": "4f9b2c1a-8e2d-4f11-9a3b-7e6d5c4b3a21",
    "username": "gamer_ali",
    "display_name": "علی رضایی",
    "phone": "09121112233",
    "email": "ali@example.com",
    "is_verified": 0,
    "status": "active"
  },
  "token_data": {
    "token": "a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "token_type": "bearer",
    "expires_at": "2027-11-13 18:00:00"
  }
}
```

---

### ورود بدون رمز با شمارهٔ موبایل

برای سرویس مدیریت‌شده، «فرم داخلی» و «ورود پیامکی با کاوه‌نگار» را در مدیریت SSO روشن کنید. هر دو فراخوانی از بک‌اند با هدر `Authorization: Service <client_id>:<secret>` و JSON انجام می‌شوند.

1. `POST /api/auth.php?action=sms_request` با `{"phone":"09121112233"}` یک `request_id` برمی‌گرداند. پیامک به شمارهٔ تأییدشدهٔ حساب فعال ارسال می‌شود. اعتبار کد ۱۸۰ ثانیه و فاصلهٔ ارسال ۶۰ ثانیه است.
2. `POST /api/auth.php?action=sms_verify` با `{"request_id":"<id>","code":"123456"}` اطلاعات مجاز حساب و `token_data` را می‌دهد. برای `OTP_REQUIRED` همان دو فیلد را همراه `otp` عامل دوم بفرستید.

برای مثال PHP، پاسخ خطاها و ایجاد نشست مشترک، [راهنمای اتصال سایت](SSO_API_FA.md) را بخوانید.

### ۳.۳. استعلام و اعتبارسنجی توکن (Verify Token & User Identity)
* **مسیر (Endpoint):** `POST /api/auth.php?action=verify_token`
* **توضیحات:** سرویس‌های خارجی پس از دریافت توکن از کلاینت، با فراخوانی این اندپوینت اصالت توکن، مشخصات کاربر، وضعیت وریفای و مانده لحظه‌ای کیف پول را استعلام می‌کنند.

#### نمونه درخواست:
```json
{
  "token": "a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6"
}
```

#### نمونه پاسخ موفق:
```json
{
  "success": true,
  "user": {
    "id": 15,
    "uuid": "4f9b2c1a-8e2d-4f11-9a3b-7e6d5c4b3a21",
    "username": "gamer_ali",
    "display_name": "علی رضایی",
    "phone": "09121112233",
    "email": "ali@example.com",
    "is_verified": 0,
    "status": "active"
  },
  "wallet": {
    "balance_irr": 5000000,
    "balance_formatted": "500,000 تومان"
  }
}
```

---

### ۳.۴. مشاهده پروفایل و تاریخچه تراکنش‌ها (Get Profile & Ledger)
* **مسیر (Endpoint):** `GET /api/auth.php?action=profile` (با هدر `Authorization: Bearer <TOKEN>`)
* **توضیحات:** دریافت جزئیات هویتی و آخرین تراکنش‌های مالی کاربر از دفترکل متمرکز.

---

### ۳.۵. خروج سراسری

`POST /api/auth.php?action=logout` با توکن معتبر همهٔ نشست‌ها، کدها و توکن‌های آن حساب را باطل می‌کند. توکن را با هدر `Authorization: Bearer <TOKEN>` بفرستید. فیلد `token` در بدنه نیز پشتیبانی می‌شود. اگر توکن از قبل باطل یا منقضی شده باشد، پاسخ `revoked=false` است و نشست‌های جدید حساب تحت تأثیر قرار نمی‌گیرند.

- `200` با `success: true` پس از ابطال توکن یا تکرار درخواست با همان توکن.
- `401` اگر توکن ارسال نشود یا قالب ۶۴ کاراکتری هگزادسیمال را نداشته باشد.
- `405` برای درخواست خروج با `GET`.
- `503` اگر ذخیره‌سازی موقتاً در دسترس نباشد.

---

## ۴. مستندات ماژول پرداخت زرین‌پال و صدور فاکتور (Payment Module API)

> **توجه ماژولار:** این اندپوینت‌ها در صورت فعال بودن ماژول `payment_zarinpal` در دسترس هستند.

### ۴.۱. ایجاد فاکتور پرداخت ۱۰ دقیقه‌ای شاپرک (Create Invoice)
* **مسیر (Endpoint):** `POST /api/invoices.php?action=create`
* **مجوز:** اعتبارنامه سرویس با مجوز `invoices.create`. برای شارژ کیف پول مجوز `wallet.topup` هم لازم است.
* فاکتور تا ۱۰ دقیقه برای شروع پرداخت معتبر است. در صورت تکرار درخواست، همان `Idempotency-Key` را بفرستید. در نبود آن، `idempotency_key` یا `client_order_id` کلید تکرار است. استفاده مجدد از همان کلید با ورودی متفاوت پاسخ `409` می‌دهد.

#### بدنه ورودی (Request Body Schema):
| فیلد | نوع | الزامی؟ | توضیحات |
| :--- | :--- | :--- | :--- |
| `amount_irr` | int | بله | مبلغ ریالی، حداقل ۱۰٬۰۰۰ و مضرب ۱۰ |
| `description` | string | خیر | شرح خرید جهت نمایش در درگاه |
| `callback_url` | string | بله | نشانی HTTPS که دقیقاً در تنظیمات سرویس ثبت شده است |
| `client_order_id` | string | شرطی | شناسه سفارش و کلید تکرار در صورت نبود کلید جداگانه |
| `payment_kind` | string | خیر | `order` پیش‌فرض یا `wallet_topup` |
| `user_token` | string | شرطی | توکن حساب فعال، الزامی برای `wallet_topup` |

#### نمونه درخواست (JSON Request):
```json
{
  "amount_irr": 2500000,
  "description": "خرید سورس‌کد سیستم مانیتورینگ سرور",
  "callback_url": "https://testcore.venuxserver.com/callback.php",
  "client_order_id": "ORD-98421",
  "payment_kind": "order"
}
```

#### نمونه پاسخ موفق:
```json
{
  "success": true,
  "invoice_num": "INV-51ec558ef98d0f922c105e053b333cdd",
  "amount_irr": 2500000,
  "amount_toman": 250000,
  "authority": "A00000000000000000000000000123456789",
  "payment_url": "https://core.venuxserver.com/pay.php?invoice=INV-51ec558ef98d0f922c105e053b333cdd",
  "expires_at": "2026-12-01 18:10:00",
  "time_limit_seconds": 600
}
```

#### نحوه پرداخت توسط کاربر:
کلاینت کاربر را مستقیماً به آدرس `payment_url` ریدایرکت می‌کند. کاربر در درگاه بانکی شاپرک پرداخت را انجام داده و زرین‌پال کاربر را به `callback_zarinpal.php` هسته برمی‌گرداند. هسته بلافاصله تراکنش را Verify کرده، موجودی را ثبت و کاربر را با پارامترهای زیر به `callback_url` شما هدایت می‌کند:
```http
GET https://your-site.com/callback.php?status=success&invoice_num=INV-...&ref_id=12893471&order_id=ORD-98421&amount=2500000
```

---

### ۴.۲. استعلام وضعیت فاکتور (Invoice Status Inquiry)
* **مسیر (Endpoint):** `GET /api/invoices.php?action=status&invoice_num=INV-...`
* **مجوز:** اعتبارنامه سرویس مالک با مجوز `invoices.read` یا توکن کاربر فعالِ مالک فاکتور.
* قبل از تحویل سفارش، وضعیت `paid`، مبلغ و شناسه سفارش را از API بررسی کنید. برگشت مرورگر می‌تواند `pending` باشد و نیاز به پیگیری داشته باشد.

---

## ۵. مستندات ماژول پیامک کاوه‌نگار (SMS Module API)

ارسال پیامک به ماژول فعال و مجوز `sms.send` نیاز دارد. استعلام اعتبار (`account_info`) مجوز `sms.credit` و استعلام پیامک (`status`) مجوز `sms.status` برای سرویس مالک یا توکن حساب فعالِ مالک پیامک را می‌پذیرد.

### ۵.۱. ارسال پیامک ساده متنی (Send Text SMS)
* **مسیر:** `POST /api/sms.php?action=send`
* **پارامترها:** `receptor` (شماره موبایل)، `message` (متن پیامک)، `sender` (اختیاری).

### ۵.۲. ارسال پیامک با الگوی اعتبارسنجی (Lookup OTP - عبور از بلک‌لیست)
* **مسیر:** `POST /api/sms.php?action=send_otp`
* **پارامترها:**
  * `receptor`: شماره موبایل گیرنده
  * `template`: نام الگوی تأییدشده در پنل کاوه‌نگار (اختیاری). `send_otp` در صورت خالی بودن این فیلد از الگوی تأیید شماره موبایل با پیش‌فرض `VenuxMobileVerify` استفاده می‌کند. `lookup` در همین حالت از الگوی پیش‌فرض پیامک عمومی استفاده می‌کند.
  * `code`: متغیر اول الگو (کد اعتبارسنجی)
  * `token2` و `token3`: متغیرهای تکمیلی (اختیاری)

---

## ۶. مستندات ماژول بازیابی رمز عبور (Password Reset Module API)

این ماژول امکان ارسال کد اعتبارسنجی یک‌بارمصرف (OTP) از طریق پیامک یا جیمیل و بازنشانی قطعی کلمه عبور را فراهم می‌سازد:

### ۶.۱. درخواست ارسال کد تایید (Request OTP)
* **مسیر:** `POST /forgot_password.php?format=json`
* **بدنه ورودی:**
  ```json
  {
    "action": "request_otp",
    "identifier": "amir_gamer",
    "channel": "sms"
  }
  ```
  *(مقدار `channel` می‌تواند `sms` یا `email` یا `auto` باشد)*
* **پاسخ موفق (200 OK):**
  ```json
  {
    "success": true,
    "request_id": 25,
    "channel": "sms",
    "masked_destination": "0912***7890",
    "expires_in_seconds": 300,
    "message": "کد تایید ۶ رقمی به 0912***7890 ارسال شد."
  }
  ```

### ۶.۲. اعتبارسنجی کد ارسالی (Verify OTP)
* **مسیر:** `POST /forgot_password.php?format=json`
* **بدنه ورودی:**
  ```json
  {
    "action": "verify_otp",
    "request_id": 25,
    "code": "492018"
  }
  ```
* **پاسخ موفق (200 OK):**
  ```json
  {
    "success": true,
    "reset_token": "7f8b9c0d1e2f3a4b...",
    "message": "کد تایید با موفقیت احراز شد. اکنون رمز عبور جدید خود را وارد نمایید."
  }
  ```

### ۶.۳. ثبت قطعی رمز عبور جدید (Complete Reset)
* **مسیر:** `POST /forgot_password.php?format=json`
* **بدنه ورودی:**
  ```json
  {
    "action": "complete_reset",
    "reset_token": "7f8b9c0d1e2f3a4b...",
    "new_password": "MyNewSecurePassword!123"
  }
  ```
* **پاسخ موفق (200 OK):**
  ```json
  {
    "success": true,
    "message": "رمز عبور جدید شما با موفقیت ثبت گردید. اکنون می‌توانید وارد حساب کاربری خود شوید."
  }
  ```

---

## ۷. جریان ورود یکپارچه بدون پسورد در سایت‌های کلاینت (SSO Redirect Flow)

برای فرم اختصاصی سایت، قرارداد ورود با API، خروج سراسری و نمونهٔ PHP را در [راهنمای SSO](SSO_API_FA.md) بخوانید.

برای وب‌سایت‌های متصل به ونوکس سرور:
1. دکمه **«ورود با حساب کاربری یکپارچه ونوکس»** را در سایت خود قرار دهید و کاربر را هدایت کنید به:
   ```
   https://core.venuxserver.com/user_login.php?redirect_uri=https%3A%2F%2Fyour-site.com%2Fcallback.php&state=RANDOM_STATE_FROM_YOUR_SESSION
   ```
2. کاربر در هسته ونوکس لاگین می‌کند.
3. هسته کاربر را به آدرس زیر بازمی‌گرداند:
   ```
   https://your-site.com/callback.php?code=a1b2c3d4e...&state=RANDOM_STATE_FROM_YOUR_SESSION
   ```
4. سرور شما `state` را با مقدار تصادفی ذخیره‌شده در نشست مقایسه می‌کند. سپس `code` و همان `redirect_uri` را با اعتبارنامه دارای مجوز `sso.exchange` به `POST /api/auth.php?action=exchange_code` می‌فرستد. کد ۹۰ ثانیه اعتبار دارد و یک بار مصرف می‌شود. از توکن دریافتی برای `verify_token` استفاده کنید.

برای کلاینتی که `sso_pkce` در تنظیمات Core برایش فعال است، سرور کلاینت یک `code_verifier` تصادفی برای هر نشست می‌سازد و مقدار S256 آن را با نام `code_challenge` به صفحهٔ ورود یا ثبت‌نام می‌فرستد. پس از تطبیق `state`، بدنهٔ JSON درخواست تبادل باید `client_id`، `code`، `redirect_uri` و `code_verifier` را داشته باشد. Core نشانی بازگشت ثبت‌شده و ارتباط کد با چالش را بررسی می‌کند. ساختار پاسخ `token_data` در هر دو مسیر یکسان است.

---

## ۷. نمونه کدهای آماده برای انواع زبان‌ها

### نمونه کد Python (Requests):
```python
import requests

CORE_URL = "https://core.venuxserver.com"

def verify_venux_token(token: str) -> dict:
    url = f"{CORE_URL}/api/auth.php?action=verify_token"
    headers = {"Content-Type": "application/json", "Accept": "application/json"}
    payload = {"token": token}
    response = requests.post(url, json=payload, headers=headers, timeout=10)
    return response.json()

def create_zarinpal_invoice(amount_irr: int, desc: str, callback: str,
                            service_id: str, key: str, order_id: str) -> dict:
    url = f"{CORE_URL}/api/invoices.php?action=create"
    headers = {"Authorization": f"Service {service_id}:{key}", "Accept": "application/json"}
    payload = {
        "amount_irr": amount_irr,
        "description": desc,
        "callback_url": callback,
        "client_order_id": order_id
    }
    response = requests.post(url, json=payload, headers=headers, timeout=15)
    return response.json()
```

### نمونه کد JavaScript / Node.js (Fetch API):
```javascript
const CORE_URL = 'https://core.venuxserver.com';

async function verifyToken(token) {
    const res = await fetch(`${CORE_URL}/api/auth.php?action=verify_token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ token })
    });
    return await res.json();
}
```

### نمونه کد PHP (cURL):
```php
function callVenuxCore(string $endpoint, array $data = [], ?string $token = null): ?array {
    $url = "https://core.venuxserver.com/" . ltrim($endpoint, '/');
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($token) $headers[] = "Authorization: Bearer {$token}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}
```

---

## ۸. اسکیمای استاندارد برای مدل‌های هوش مصنوعی (AI Agent Tool Schema)

اگر قصد دارید این API را در یک ایجنت هوش مصنوعی (مانند OpenAI GPT Function Calling، Gemini Tools یا LangChain) استفاده کنید، تعاریف زیر را به صورت JSON Tool وارد نمایید:

```json
{
  "tools": [
    {
      "name": "venux_verify_token",
      "description": "Verifies an ecosystem user token and returns user details and wallet balance in Venux Core.",
      "parameters": {
        "type": "object",
        "properties": {
          "token": { "type": "string", "description": "The 64-char hex Bearer token issued by Venux Core." }
        },
        "required": ["token"]
      }
    },
    {
      "name": "venux_create_invoice",
      "description": "Generates a 10-minute official Shaparak payment invoice via ZarinPal REST v4.",
      "parameters": {
        "type": "object",
        "properties": {
          "amount_irr": { "type": "integer", "description": "Amount in Iranian Rials (minimum 10,000 IRR)." },
          "description": { "type": "string", "description": "Description of the order." },
          "callback_url": { "type": "string", "description": "Destination redirect URL after payment." },
          "client_order_id": { "type": "string", "description": "Order ID used to make retries idempotent." }
        },
        "required": ["amount_irr", "callback_url", "client_order_id"]
      }
    }
  ]
}
```

### رفتار به‌روز حساب و فاکتور

- `update_profile` نام نمایشی را ویرایش می‌کند. اگر مقدار متفاوتی برای ایمیل یا شماره ارسال شود، پاسخ `409` کاربر را به صفحهٔ «حساب ونوکس» برای تغییر و تأیید راه تماس راهنمایی می‌کند.
- درخواست کد بازیابی پاسخ عمومی دارد و `request_id` یک شناسهٔ موقت و کدر است. کد فقط به راه تماس تأییدشده ارسال می‌شود. کلاینت باید متن عمومی پاسخ را نشان دهد و از پاسخ امکان تشخیص وجود حساب را استنباط نکند.
- `status` و درخواست‌های قدیمی استعلام از دادهٔ ثبت‌شده می‌خوانند. سرویس مالک فاکتور با `POST` در عملیات `verify` می‌تواند تطبیق با درگاه را درخواست کند. فیلد `verification_status` آخرین وضعیت بررسی را همراه وضعیت فاکتور نشان می‌دهد.

## قرارداد v1 پرداخت و کیف پول · ۲۰۲۶/۱۲/۱۵

[تعریف OpenAPI عملیات کیف پول و ورود](core-v1.openapi.yaml) مکمل این سند است. درخواست‌های صدور تکراری همان فاکتور را همراه status، reused، payable و remaining_seconds برمی‌گردانند. payment_url و zaringate_url در وضعیت غیرقابل‌پرداخت null هستند. invoice_url برای مشاهدهٔ نتیجه باقی می‌ماند. برای فاکتور جایگزین پس از انقضا، ابتدا وضعیت سفارش را تطبیق دهید و سپس کلید جدید بسازید.

### کلید مدیریت برای کاربران آفلاین

مدیر ارشد در بخش «کلید مستر» با رمز فعلی و در صورت فعال بودن، کد دومرحله‌ای خود یک کلید بدون انقضا صادر می‌کند. در هر زمان فقط یک کلید مستر فعال است. کلید جدید در پاسخ ایجاد یا تعویض نمایش داده می‌شود. آن را در محل امن سمت سرور ذخیره کنید. تعویض، کلید قبلی را فوراً لغو می‌کند. اعتبار کلید به فعال بودن حساب مدیر صادرکننده با نقش مدیر ارشد وابسته است.

در ارتقا، کلید داخلی فعال با نام `master` در اولویت است. اگر چنین کلیدی وجود نداشته باشد، آخرین کلید داخلی فعال یا در نبود آن آخرین کلید فعال حفظ می‌شود. کلید حفظ‌شده بدون انقضا می‌شود و مجوزها و سرویس قبلی خود را حفظ می‌کند. کلیدهای فعال دیگر لغو می‌شوند. تعویض از پنل، کلید مستر با دسترسی کامل صادر می‌کند.

```http
POST /api/system.php?resource=wallet
Authorization: System <key>
Content-Type: application/json

{"action":"balance","user_id":125}
```

برای همهٔ عملیات از HTTPS و POST با بدنهٔ JSON استفاده کنید. تنها پارامتر URL نام گروه در `resource` است. کلید مستر جدید تمام عملیات SYSTEM را پوشش می‌دهد. برای انتخاب محدودهٔ سرویس، `client_id` ثبت‌شده را در بدنه بفرستید. بدون آن، محدودهٔ داخلی `system.admin` استفاده می‌شود. هنگام استعلام یا فهرست‌کردن پرداخت و تراکنش، همان شناسهٔ سرویس زمان ثبت را بفرستید.

| گروه | عملیات | ورودی و محدوده |
|---|---|---|
| wallet | balance, deposit, withdraw | قرارداد کیف پول با user_id کاربر فعال، بدون نیاز به ورود او |
| wallet | transactions | user_id و فیلترهای تاریخچه، محدود به تراکنش‌های مستقیم سرویس انتخابی |
| wallet | transaction_status | reference_id متعلق به همان سرویس |
| invoices | create | user_id به جای توکن، amount_irr و کلید یکتا مطابق قرارداد فاکتور |
| invoices | list | user_id و صفحه‌بندی، محدود به فاکتورهای سرویس انتخابی |
| invoices | status, verify | شناسه فاکتور یا درگاه همان سرویس، امکان client_order_id برای status |
| payments | purchase, topup, status, list | شناسهٔ سرویس و ورودی‌های خرید یا شارژ مطابق بخش پرداخت |

برای حساب داخلی `system.admin` فاکتور سفارش از گروه `invoices` با آدرس بازگشت خالی صادر می‌شود. سرویس‌های ثبت‌شده از callback مجاز خود استفاده می‌کنند و برای شارژ از `invoices.create` به `wallet.topup` نیاز دارند. واریز یا برداشت مستقیم شامل همهٔ کاربران فعال است. برای درخواست تکراری پولی همان سرویس و همان reference_id را به کار ببرید.

سایت `venuxserver.com` با کلید مستر SYSTEM و `client_id: vnserver` به محدودهٔ مالی خود وصل می‌شود. Core نشانی دقیق `https://venuxserver.com/order/callback` را برای صدور و بازگشت پرداخت این سایت می‌پذیرد. مجوزهای Service و SSO از تنظیمات همان سرویس خوانده می‌شوند.

سقف درخواست برای هر کلید ۱۲۰ بار در دقیقه است. وضعیت‌های ۴۰۱، ۴۰۳ و ۴۲۹ به‌ترتیب نشان‌دهندهٔ کلید نامعتبر، مجوز ناکافی و محدودیت تعداد درخواست هستند. گزارش پنل ۳۰ درخواست اخیر دارای کلید معتبر در محدودهٔ نرخ مجاز را با نام عملیات، شناسهٔ کاربر ارسالی و کد HTTP نمایش می‌دهد.

### استعلام موجودی قابل برداشت

در `POST /api/wallet.php` با `Authorization: Service <client_id>:<key>` و `Content-Type: application/json` فقط شناسه کاربر و اکشن لازم است. مجوز مستقل `wallet.balance` را فقط به سرویس‌های مورد اعتماد بدهید. این مجوز برای استعلام هر کاربر فعال کافی است و اجازه تغییر موجودی نمی‌دهد.

```json
{"action":"balance","user_id":125}
```

پاسخ موفق، موجودی قابل برداشت را پس از کسر مبالغ مسدود به ریال برمی‌گرداند. موجودی صفر نیز پاسخ موفق دارد.

```json
{"success":true,"user_id":125,"balance_irr":200000}
```

شناسه نامعتبر با ۴۰۰، نبود مجوز با ۴۰۳ و نبود کیف پول یا غیرفعال بودن حساب با ۴۰۴ پاسخ داده می‌شود.

### استعلام رسید کیف پول

سرویس دارای مجوز `wallet.transaction_status` می‌تواند با `POST /api/wallet.php` و بدنهٔ زیر رسید یکی از واریزها یا برداشت‌های خودش را دریافت کند.

```json
{"action":"transaction_status","reference_id":"order-10026"}
```

پاسخ موفق شامل `status: posted`، نوع عملیات در `action`، شناسه تراکنش، شناسه کاربر، مبلغ ریالی، موجودی قبل و بعد و زمان ثبت است. اگر برای این سرویس و شناسه رسیدی ثبت نشده باشد، پاسخ `404 TRANSACTION_NOT_FOUND` برمی‌گردد.

### تاریخچه تراکنش‌های کیف پول

در `POST /api/wallet.php`، اکشن `transactions` با توکن کاربر همهٔ سوابق کیف پول همان حساب را صفحه‌بندی می‌کند. با اعتبارنامهٔ سرویس، `wallet.transactions` و `user_id` لازم است و نتیجه به واریزها و برداشت‌های ثبت‌شده به نام همان سرویس محدود است.

```json
{"action":"transactions","limit":25,"type":"withdraw","from":"2026-12-01","to":"2027-01-01"}
```

`type`، `from` و `to` اختیاری‌اند. ابتدای بازه شامل و انتهای آن خارج از بازه است و تاریخ‌ها با ساعت دیتابیس محاسبه می‌شوند. مبلغ هر ردیف در `amount_irr` علامت‌دار است.

### فهرست فاکتورها و استعلام با شناسه سفارش

`GET /api/invoices.php?action=list&limit=25` یا معادل آن با `POST`، فاکتورهای متعلق به کاربر احراز هویت‌شده را از جدید به قدیم برمی‌گرداند. اعتبارنامه سرویس به مجوز `invoices.list` و پارامتر `user_id` نیاز دارد و فقط فاکتورهای صادرشده توسط همان سرویس را دریافت می‌کند.

در هر دو فهرست، اندازهٔ پیش‌فرض صفحه ۵۰ و سقف آن ۱۰۰ است. اگر `next_before_id` مقدار دارد، آن را به‌عنوان `before_id` همراه همان فیلترها بفرستید. مقدار `null` یعنی آخرین صفحه.

برای استعلام فاکتور با شماره سفارش، سرویس دارای مجوز `invoices.read` می‌تواند `GET /api/invoices.php?action=status&client_order_id=order-10026` را فراخوانی کند. نتیجه به فاکتورهای همان سرویس محدود است. اگر چند فاکتور با آن شناسه پیدا شود، پاسخ `409 AMBIGUOUS_CLIENT_ORDER_ID` برمی‌گردد و استعلام هر فاکتور با `invoice_num` ممکن است.

### واریز و برداشت مستقیم سرویس‌ها

`POST /api/wallet.php` با `Content-Type: application/json` و `Authorization: Service <client_id>:<key>` کار می‌کند. مجوز `wallet.deposit` برای واریز و `wallet.withdraw` برای برداشت مستقل است. سرویس مسئول بررسی مجوز کاربر و مبلغ است. کلید سرویس را فقط در سرور نگه دارید. شارژ آنلاین با `create` و `payment_kind=wallet_topup` پس از تأیید درگاه ثبت می‌شود و نیازی به واریز مجدد ندارد.

```json
{"action":"deposit","user_id":125,"amount_irr":500000,"reference_id":"credit-125","description":"اعتبار هدیه"}
```

```json
{"action":"withdraw","user_id":125,"amount_irr":300000,"reference_id":"order-10026","description":"خرید سرویس"}
```

نمونه پاسخ برداشت

```json
{"success":true,"transaction_id":8522,"user_id":125,"amount_irr":300000,"balance_before":500000,"balance_after":200000,"reference_id":"order-10026"}
```

هر پنج فیلد الزامی است. مبلغ به ریال و شناسه کاربر اعداد صحیح مثبت هستند. توضیح حداکثر ۲۵۰ نویسه و شناسه عملیات بین ۱ تا ۱۰۰ نویسه از مجموعه `A-Za-z0-9_.:-` است. پس از موفقیت، همان شناسه برای همان کلاینت و ورودی یکسان، رسید قبلی را برمی‌گرداند. پس از قطع ارتباط همان درخواست را تکرار کنید. برای برگشت وجه شناسه جدید لازم است.

خطای ۴۰۰ برای ورودی نامعتبر، ۴۰۳ برای مجوز ناکافی، ۴۰۴ برای نبود کیف پول فعال، ۴۰۵ برای متد نامعتبر و ۵۰۳ برای خطای داخلی است. پاسخ ۴۰۹ شامل `error_code` با مقدار `REFERENCE_CONFLICT`، `INSUFFICIENT_BALANCE`، `WALLET_UNAVAILABLE` یا `BALANCE_LIMIT` است. در صورت کسری موجودی، `balance_irr` و `required_irr` هم ارسال می‌شوند.

ورود حساب دومرحله‌ای با فیلد otp انجام می‌شود. پاسخ OTP_REQUIRED درخواست کد جدید است. برای پیگیری خطای API از هدر X-Request-ID استفاده کنید.
