# 📖 راهنمای استفاده و جریان احراز هویت متمرکز (Auth UI & SSO Redirect Guide)

ماژول `auth_ui` رابط کاربری تحت وب و بصری ثبت‌نام و ورود متمرکز کاربران به اکوسیستم ونوکس را فراهم می‌کند. در این روش سایت‌های متصل نیازی به ساخت فرم‌های پیچیده ورود یا ذخیره رمز عبور ندارند و کاربران با یک کلیک از طریق هسته ونوکس احراز هویت می‌شوند.

---

### ۱. جریان احراز هویت ریدایرکت (SSO Flow)

```mermaid
sequenceDiagram
    autonumber
    actor User as کاربر / مشتری
    participant ClientSite as وب‌سایت متصل (مثلاً TestCore یا ونوکس کفش)
    participant AuthUI as ماژول Auth UI (هسته ونوکس)
    participant CoreAPI as هسته و API احراز هویت (Core Engine)

    User->>ClientSite: کلیک روی «ورود» یا «ثبت‌نام»
    ClientSite->>AuthUI: هدایت کاربر با redirect_uri و state
    AuthUI->>User: نمایش فرم گرافیکی ثبت‌نام / ورود متمرکز
    User->>AuthUI: تکمیل مشخصات و ارسال فرم
    AuthUI->>CoreAPI: فراخوانی داخلی موتور احراز هویت هسته
    CoreAPI-->>AuthUI: تایید مشخصات و صدور کد کوتاه‌عمر
    AuthUI->>ClientSite: بازگشت کاربر با code و state
    ClientSite->>CoreAPI: تبادل کد یک‌بارمصرف با exchange_code
    ClientSite->>CoreAPI: استعلام مشخصات و موجودی کیف پول با توکن (verify_token)
    ClientSite-->>User: ورود موفق و نمایش پنل کاربری در سایت متصل
```

---

### ۲. اتصال وب‌سایت‌ها به صفحه ورود و ثبت‌نام

#### الف) هدایت به صفحه ثبت‌نام:
کاربران را به لینک زیر منتقل کنید:
```
https://core.venuxserver.com/register.php?redirect_uri=https%3A%2F%2Fyour-site.com%2Fcallback.php&state=RANDOM_STATE_FROM_YOUR_SESSION
```

#### ب) هدایت به صفحه ورود:
```
https://core.venuxserver.com/user_login.php?redirect_uri=https%3A%2F%2Fyour-site.com%2Fcallback.php&state=RANDOM_STATE_FROM_YOUR_SESSION
```

---

### ۳. تبادل کد در سرور سایت شما

نشانی HTTPS بازگشت باید در تنظیمات سرویس ثبت شود. پس از ورود یا ثبت‌نام، هسته کاربر را با کد و همان `state` برمی‌گرداند.

```
https://your-site.com/callback.php?code=4f8a9b2c3d...&state=RANDOM_STATE_FROM_YOUR_SESSION
```

سرور سایت ابتدا `state` را با مقدار ذخیره‌شده در نشست مقایسه می‌کند. سپس `code` و همان `redirect_uri` را به `POST /api/auth.php?action=exchange_code` با هدر `Authorization: Service <client_id>:<key>` و مجوز `sso.exchange` می‌فرستد. کد ۹۰ ثانیه و یک بار اعتبار دارد. توکن برگشتی در `token_data.token` برای استعلام حساب استفاده می‌شود.

- **آدرس:** `POST https://core.venuxserver.com/api/auth.php?action=verify_token`
- **هدر:** `Authorization: Bearer 4f8a9b2c3d...` یا ارسال پارامتر `token`

#### پاسخ مشخصات کاربر و کیف پول:
```json
{
  "success": true,
  "user": {
    "id": 14,
    "uuid": "4f18d783-65c2-487b-8e3b-9a2c3b4e5f6a",
    "username": "kasra_dev",
    "display_name": "کسری باقری",
    "phone": "09121234567",
    "email": "kasra@example.com",
    "is_verified": true,
    "balance_irr": 5000000
  },
  "expires_at": "2026-12-13 15:30:00"
}
```

---

### ۴. قابلیت‌های پوسته گرافیکی ماژول

1. **پشتیبانی کامل از دو تم رنگی استاندارد:**
   - تم دارک سرمه‌ای پیش‌فرض (`#0a0f1d`)
   - تم روشن کرمی و آبی آسمانی (`#fbf8f2` و `#0284c7`) با قابلیت سوییچ در لحظه بدون پرش تصویر.
2. **طراحی واکنش‌گرا (Responsive Design):** بهینه‌شده برای موبایل، تبلت و دسکتاپ.
3. **نمایش و مخفی‌سازی رمز عبور:** دکمه چشم برای مشاهده رمز هنگام تایپ.
4. **استخراج جامع متادیتا:** ثبت خودکار آی‌پی، سیستم‌عامل، نوع دستگاه و مرورگر کاربر در لاگ‌های امنیتی هنگام ارسال فرم.
