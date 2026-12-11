# 📖 راهنمای استفاده و اتصال به ماژول پرداخت زرین‌پال و فاکتورها (Payment ZarinPal)

این ماژول وظیفه صدور فاکتورهای ۱۰ دقیقه‌ای، اتصال به درگاه شاپرک زرین‌پال (REST v4)، اعتبارسنجی تراکنش‌ها و تسویه آنلاین را بر عهده دارد. تمامی وب‌سایت‌ها، فروشگاه‌ها و ربات‌های متصل به اکوسیستم ونوکس می‌توانند به آسانی از این وب‌سرویس استفاده کنند.

---

### ۱. گردش کار و جریان پرداخت (Workflow)

```mermaid
sequenceDiagram
    autonumber
    actor Customer as مشتری
    participant ClientSite as وب‌سایت پذیرنده (مانند TestCore)
    participant VenuxCore as هسته ونوکس (ماژول زرین‌پال)
    participant ZarinPal as درگاه زرین‌پال / شاپرک

    ClientSite->>VenuxCore: درخواست صدور فاکتور ۱۰ دقیقه‌ای (POST /api/invoices.php?action=create)
    VenuxCore->>ZarinPal: استعلام و ایجاد شناسه پرداخت (Authority)
    ZarinPal-->>VenuxCore: بازگرداندن شناسه Authority
    VenuxCore-->>ClientSite: بازگرداندن اطلاعات فاکتور و payment_url
    ClientSite->>Customer: هدایت مشتری به درگاه شاپرک (payment_url)
    Customer->>ZarinPal: ورود اطلاعات کارت بانکی و پرداخت
    ZarinPal->>VenuxCore: بازگشت به هسته ونوکس (callback_zarinpal.php)
    VenuxCore->>ZarinPal: تایید نهایی تراکنش (Payment Verify)
    VenuxCore->>ClientSite: هدایت نهایی مشتری به آدرس بازگشت پذیرنده با RefID
```

---

### ۲. صدور فاکتور ۱۰ دقیقه‌ای (`action=create`)

برای صدور فاکتور جدید، درخواست `POST` را به اندپوینت زیر ارسال کنید:

- **آدرس اندپوینت:** `https://core.venuxserver.com/api/invoices.php?action=create`
- **فرمت ارسال:** `JSON` یا `x-www-form-urlencoded`
- **احراز هویت:** درخواست سروربه‌سرور با هدر `Authorization: Service <client_id>:<key>` و مجوز `invoices.create`

#### جدول پارامترهای ورودی:

| نام پارامتر | نوع داده | الزامی؟ | توضیحات |
| :--- | :--- | :---: | :--- |
| `amount_irr` | عدد صحیح | **بله** | مبلغ فاکتور به **ریال** (حداقل ۱۰,۰۰۰ ریال معادل ۱,۰۰۰ تومان). |
| `description` | رشته | خیر | شرح خرید که در صفحه درگاه نمایش داده می‌شود. |
| `callback_url` | رشته (URL) | **بله** | نشانی HTTPS ثبت‌شده برای سرویس. |
| `payment_kind` | رشته | خیر | پیش‌فرض `order` است. برای شارژ از `wallet_topup` با مجوز `wallet.topup` استفاده کنید. |
| `client_order_id` | رشته | شرطی | شناسه سفارش و کلید تکرار در صورت نبود هدر `Idempotency-Key` یا فیلد `idempotency_key`. |
| `user_token` | رشته | شرطی | توکن حساب فعال، الزامی برای شارژ کیف پول. |

#### نمونه بدنه درخواست (JSON):
```json
{
  "amount_irr": 500000,
  "description": "خرید سورس کد سامانه گیمینگ ونوکس",
  "callback_url": "https://testcore.venuxserver.com/callback.php",
  "client_order_id": "ORD-1042",
  "payment_kind": "order"
}
```

#### نمونه پاسخ دریافتی در صورت موفقیت (JSON):
```json
{
  "success": true,
  "invoice_num": "INV-20261113153000-8421",
  "authority": "S00000000000000000000000000000abc123",
  "amount_irr": 500000,
  "amount_toman": 50000,
  "expires_at": "2026-11-13 15:40:00",
  "time_limit_seconds": 600,
  "payment_url": "https://core.venuxserver.com/pay.php?invoice=INV-20261113153000-8421",
  "invoice_url": "https://core.venuxserver.com/pay.php?invoice=INV-20261113153000-8421"
}
```

> [!IMPORTANT]
> بلافاصله مشتری را به آدرس `payment_url` هدایت کنید. این فاکتور دقیقاً **۱۰ دقیقه (۶۰۰ ثانیه)** اعتبار دارد و پس از آن به طور خودکار منقضی می‌شود.

---

### ۳. دریافت نتیجه پرداخت در سایت پذیرنده (Callback)

پس از انجام پرداخت در شاپرک، هسته ونوکس اعتبارسنجی را مستقیماً با سرور زرین‌پال انجام داده و مشتری را به `callback_url` شما به همراه پارامترهای زیر هدایت می‌کند:

#### در صورت پرداخت موفق:
```
https://your-site.com/callback.php?status=success&invoice_num=INV-20261113153000-8421&ref_id=123456789&order_id=ORD-1042&amount=500000
```
- `status`: مقدار `success`
- `ref_id`: کد رهگیری رسمی شاپرک زرین‌پال
- `order_id`: شناسه سفارش ارسالی شما
- `amount`: مبلغ تاییدشده به ریال

#### در صورت لغو یا خطای پرداخت:
```
https://your-site.com/callback.php?status=failed&invoice_num=INV-20261113153000-8421&order_id=ORD-1042&amount=500000
```

#### در صورت اتمام مهلت ۱۰ دقیقه:
```
https://your-site.com/callback.php?status=expired&invoice_num=INV-20261113153000-8421&order_id=ORD-1042&amount=500000
```

---

### ۴. استعلام وضعیت فاکتور (`action=status`)

جهت اطمینان از وضعیت هر فاکتور یا استعلام در پس‌زمینه (Cron Job / Webhook):

- **متد:** `GET` یا `POST`
- **آدرس:** `https://core.venuxserver.com/api/invoices.php?action=status&invoice_num=INV-20261113153000-8421`
- **احراز هویت:** سرویس مالک با مجوز `invoices.read` یا توکن کاربر فعالِ مالک فاکتور. پیش از تحویل سفارش، وضعیت `paid`، مبلغ و شناسه سفارش را از API بررسی کنید. اگر نتیجه بازگشت مرورگر `pending` است، همان فاکتور را پیگیری کنید.

#### پاسخ نمونه:
```json
{
  "success": true,
  "invoice_num": "INV-20261113153000-8421",
  "client_order_id": "ORD-1042",
  "amount_irr": 500000,
  "status": "paid",
  "payment_ref_id": "123456789",
  "expires_at": "2026-11-13 15:40:00",
  "paid_at": "2026-11-13 15:34:12",
  "is_expired": false
}
```

---

### ۵. تنظیمات در پنل مدیریت هسته

در پنل مدیریت ونوکس (`control/settings.php`) می‌توانید موارد زیر را تغییر دهید:
1. **کد پذیرنده (Merchant ID):** کد ۳۶ کاراکتری دریافت‌شده از `my.zarinpal.com`.
2. **حالت درگاه:** درگاه زنده شاپرک (`payment.zarinpal.com`) یا محیط آزمایشی سندباکس (`sandbox.zarinpal.com`).
3. **تست آنلاین ارتباط:** ارسال فوری درخواست آزمایشی به وب‌سرویس زرین‌پال و استعلام صحت دسترسی سرور.
