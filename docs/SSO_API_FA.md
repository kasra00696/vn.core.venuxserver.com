# اتصال سایت به ورود یکپارچهٔ Venux با فرم اختصاصی

برای ترتیب ساخت مسیرها و آزمون اولین سایت از [راهنمای راه‌اندازی یک سایت](SSO_SITE_SETUP_FA.md) شروع کن.

این راهنما برای توسعه‌دهندهٔ یک سایت داخلی مورد اعتماد است. تمام صفحه‌های ورود، ثبت‌نام، وارد کردن کد دومرحله‌ای، خطا و خروج در دامنهٔ خود سایت ساخته می‌شوند. نمونهٔ قابل استفادهٔ PHP در [VenuxIdentity.php](VenuxIdentity.php) قرار دارد. قرارداد HTTP برای زبان‌های دیگر در همین سند آمده است.

## ۱. مدل اتصال

سه جزء داریم. مرورگر فقط کوکی نشست محلی سایت و کوکی اختصاصی Core را روی دامنهٔ مربوط به هر کدام نگه می‌دارد. بک‌اند سایت توکن کاربر را در نشست سمت سرور نگه می‌دارد. Core اعتبار حساب و تمام نشست‌ها را کنترل می‌کند.

- برای ورود صرفاً API، بک‌اند می‌تواند `login` یا `register` را بدون `browser_handoff` صدا بزند و توکن را با `verify_token` بررسی کند. این روش برای برنامه‌ای که اشتراک خودکار نشست مرورگر نمی‌خواهد کافی است.
- برای ورود خودکار بین دامنه‌ها دو عبور کوتاه مرورگر لازم است. بررسی اولیه با GET و ساخت نشست مشترک پس از ورود با POST انجام می‌شود. `sso_session.php` در مسیر موفق و مهمان مستقیماً به سایت برمی‌گردد و فرم ورود نمایش نمی‌دهد. درخواست سرور به سرور به‌تنهایی نمی‌تواند کوکی مخصوص Core را در مرورگر کاربر قرار دهد.
- تنها عمل خروج کاربر **خروج از تمام سایت‌ها و تمام دستگاه‌ها** است. هر سایت باید اعتبار توکن را در هر درخواست محافظت‌شده کنترل کند. هیچ مجوز محلی دائمی از روی شناسهٔ ذخیره‌شده صادر نکنید.

## ۲. ثبت سایت

در پنل Core با سوپرادمین وارد «مدیریت SSO» شوید. برای هر محیط یک سرویس با شناسه و کلید مستقل بسازید.

| فیلد | نمونه یا قاعده |
|---|---|
| شناسه | `portal`، حروف کوچک انگلیسی، رقم، خط تیره و زیرخط، تا ۶۴ کاراکتر |
| نام | پنل مشتریان |
| Callback | `https://portal.example.com/auth/callback`، آدرس کامل HTTPS بدون پارامتر، fragment یا wildcard؛ حداکثر ۱۰ نشانی یکتا، هر کدام در یک خط |
| فعال | روشن |
| فرم داخلی | برای دریافت رمز در سایت مورد اعتماد روشن شود |
| اعتبار | ۱ تا ۹۰ روز، پیشنهاد شروع ۷ روز |
| اطلاعات اضافی | فقط در صورت نیاز `email`، `phone` یا `balance_irr` |
| الزام دومرحله‌ای | فقط برای حساب‌هایی که از قبل TOTP دارند. ثبت‌نام مستقیم با این سیاست پاسخ ۴۰۳ می‌دهد |
| وب‌هوک | اختیاری، همان مبدأ HTTPS بازگشت روی پورت ۴۴۳ با مسیر اختصاصی، مانند `https://portal.example.com/hooks/venux` |

کلید ۶۴ رقمی هگز را هنگام ساخت ذخیره کنید. تعویض کلید فوری است. نسخهٔ جدید را در مخزن اسرار یا محیط اجرای بک‌اند تنظیم کنید. تغییر تنظیمات، کدهای مصرف‌نشدهٔ سرویس را باطل می‌کند. تعلیق یا فعال‌سازی الزام دومرحله‌ای، توکن‌های آن سرویس را هم باطل می‌کند. بخش سرویس‌های فایل، تنظیمات قدیمی `config/integrations.local.php` را نمایش می‌دهد. برای شناسه یا callback موجود، ورودی تکراری نسازید.

## ۳. قرارداد HTTP

مبدأ ثابت `https://core.venuxserver.com` است. برای عملیات زیر از `POST /api/auth.php?action=...` با `Content-Type: application/json` استفاده کنید. در هر درخواست مقدار هدر پاسخ `X-Request-ID` را برای پیگیری دریافت کنید.

| action | هدر Authorization | نتیجه |
|---|---|---|
| `login` | `Service portal:<secret>` | ۲۰۰، `user` و `token_data` |
| `sms_request` | همان Service | ۲۰۰، شناسهٔ درخواست پیامک |
| `sms_verify` | همان Service | ۲۰۰، توکن ورود و اطلاعات مجاز حساب |
| `register` | همان Service | ۲۰۱، حساب جدید و توکن |
| `exchange_code` | شناسه و PKCE در بدنه | ۲۰۰، `token_data` |
| `verify_token` | `Bearer <token>` | ۲۰۰، `user`، `client_id` و `expires_at` یا ۴۰۱ |
| `profile` | همان Bearer | پروفایل محدود به مجوزهای هویتی |
| `logout` | همان Bearer | ۲۰۰، `scope=global` و `revoked` |

برای سرویس مدیریت‌شده، هدر Service را در ورود و ثبت‌نام حتماً بفرستید و `client_id` پاسخ بررسی توکن را با شناسهٔ خودتان تطبیق دهید. مسیر عمومی قدیمی بدون این هدر قرارداد جداگانه دارد. کلیدهای System مالی در این جریان کاربردی ندارند. توکن هویتی مجوز ویرایش پروفایل، عملیات فاکتور، پیامک یا تراکنش کیف پول نمی‌دهد.

## ۴. اولین بازدید و ورود خودکار

۱. در صورت وجود توکن محلی، ابتدا بخش ۷ را اجرا کنید. در حالت مهمان، برای هر تلاش `state` تصادفی و `code_verifier` مستقل تولید و همراه مقصد داخلی و زمان انقضا در نشست سرور ذخیره کنید. نمونهٔ PHP فقط یک فرایند هم‌زمان در هر نشست پشتیبانی می‌کند. برای چند تب از نگاشت state به فرایند با محدودیت تعداد و زمان استفاده کنید.

```php
$state = bin2hex(random_bytes(24));
$verifier = bin2hex(random_bytes(32));
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
```

۲. مرورگر را در همان پنجره به نشانی زیر هدایت کنید. تمام مقادیر با استاندارد URL کدگذاری شوند.

```http
GET /sso_session.php?prompt=none&redirect_uri=https%3A%2F%2Fportal.example.com%2Fauth%2Fcallback&state=STATE&code_challenge=CHALLENGE
```

۳. در callback ابتدا state را با مقدار ذخیره‌شده و منقضی‌نشده به‌صورت ثابت‌زمان مقایسه و یک‌بار مصرف کنید. طول state بین ۱۶ و ۲۵۶ و verifier بین ۴۳ و ۱۲۸ کاراکتر از مجموعهٔ `A-Z a-z 0-9 . _ ~ -` است. challenge خروجی S256 با طول ۴۳ است.

- `code` دریافت شده است. آن را یک بار و حداکثر ظرف ۹۰ ثانیه از بک‌اند مبادله کنید.
- `error=login_required` یعنی نشست مشترک فعالی پیدا نشد. `browser_challenge` را در نشست سمت سرور حداکثر ۱۰ دقیقه نگه دارید، سپس فرم اختصاصی خودتان را نشان دهید. در بازدیدهای مهمان از تکرار خودکار بررسی جلوگیری کنید. اگر challenge دریافت نشد تنظیم فرم داخلی را بررسی کنید.
- `error=temporarily_unavailable` یعنی بررسی کامل نشده است. صفحهٔ تلاش دوباره نمایش دهید. دسترسی محافظت‌شده را باز نکنید.

```json
{
  "client_id": "portal",
  "redirect_uri": "https://portal.example.com/auth/callback",
  "code": "<code>",
  "code_verifier": "<original verifier>"
}
```

بدنهٔ بالا را به `exchange_code` بفرستید. در موفقیت، توکن در `token_data.token` است. بعد از بررسی توکن، شناسهٔ نشست محلی را تعویض و کاربر را با ۳۰۳ به مقصد داخلی از قبل تأییدشده منتقل کنید. از صفحهٔ callback پارامترهای حساس را به آمارگیر، لاگ دسترسی یا referrer منتقل نکنید.

## ۵. ورود و ثبت‌نام با ظاهر سایت

فرم سایت به بک‌اند خودش POST می‌کند. CSRF، محدودیت تلاش، طول ورودی و HTTPS را همان‌جا کنترل کنید. نام کاربری یا ایمیل یا شماره موبایل در `identifier` قرار می‌گیرد. برای اتصال نشست یک state تازه بسازید و آن را در سمت سرور نگه دارید.

```json
{
  "identifier": "customer@example.com",
  "password": "<password>",
  "browser_handoff": {
    "redirect_uri": "https://portal.example.com/auth/callback",
    "browser_challenge": "<64 hex from silent check>",
    "state": "<new random state>"
  }
}
```

در پاسخ ۴۰۱ با `error_code=OTP_REQUIRED` فرم کد برنامهٔ رمزساز را نشان دهید. همان درخواست را با رمز و فیلد رشته‌ای `otp` مانند `"012345"` تکرار کنید. رمز را در لاگ، نشست یا فضای ذخیره‌سازی مرورگر ذخیره نکنید. `MFA_SETUP_REQUIRED` یعنی این حساب ابتدا باید ورود دومرحله‌ای را فعال کند.

برای ثبت‌نام `action=register` و بدنهٔ زیر را استفاده کنید. حداقل یکی از ایمیل و تلفن لازم است. نام کاربری تا ۵۰ نویسه، نام نمایشی تا ۱۰۰ نویسه و رمز از ۶ نویسه تا ۷۲ بایت پذیرفته می‌شود. قالب موبایل نهایی `09xxxxxxxxx` است.

```json
{
  "username": "sample_person",
  "display_name": "کاربر نمونه",
  "email": "customer@example.com",
  "password": "<password>",
  "browser_handoff": {
    "redirect_uri": "https://portal.example.com/auth/callback",
    "browser_challenge": "<challenge>",
    "state": "<new state>"
  }
}
```

نمونهٔ پاسخ موفق با دادهٔ فرضی

```json
{
  "success": true,
  "user": {"id": 42, "uuid": "<uuid>", "username": "sample_person", "display_name": "کاربر نمونه", "is_verified": false},
  "token_data": {"token": "<64 hex>", "token_type": "bearer", "expires_at": "2027-01-01 10:00:00"},
  "browser_handoff": {"code": "<single use code>", "expires_in": 90}
}
```

در صورت وجود `browser_handoff_error` یا گم شدن پاسخ پس از ثبت‌نام، ممکن است حساب قبلاً ساخته شده باشد. مسیر بررسی نشست و سپس ورود را دوباره آغاز کنید. درخواست ثبت‌نام را کورکورانه تکرار نکنید.

کاربر دارای ورود دومرحله‌ای می‌تواند از بخش امنیت حساب، پس از تأیید رمز و عامل دوم، هشت کد بازیابی یک‌بارمصرف بگیرد. فیلد otp باید ورود کد بازیابی ۲۰ کاراکتری شامل حروف کوچک انگلیسی a تا f و رقم را نیز بپذیرد.

### ورود با شماره موبایل و کد پیامک کاوه‌نگار

این روش ورود مستقل از رمز عبور است. حساب باید فعال باشد و شماره در آن ثبت شده باشد. ورود موفق با کد پیامک و عامل دوم در صورت فعال بودن، شماره را برای بازیابی رمز تأیید می‌کند. برای شمارهٔ ناشناس حساب جدید ایجاد نمی‌شود. وارد کردن موبایل در `identifier` همچنان به رمز عبور نیاز دارد.

**فعال‌سازی**

1. در مدیریت ماژول‌ها `sms_kavenegar` را فعال کنید. در تنظیمات پیامک، ارسال و کلید کاوه‌نگار را تنظیم کنید و حالت «الگوی تأیید شماره موبایل» را تست کنید. الگوی پیش‌فرض `VenuxMobileVerify` است و باید در پنل کاوه‌نگار تأیید شده باشد و یک کد شش‌رقمی را در `%token` بپذیرد.
2. در مدیریت SSO، تب سرویس‌ها، ویرایش سرویس مدیریت‌شده، گزینه‌های «فعال»، «فرم داخلی سایت مورد اعتماد» و «ورود پیامکی با کاوه‌نگار» را روشن کنید. برای سرویس فایلی با فرم داخلی و PKCE، بخش «ورود پیامکی با کاوه‌نگار» را روی همان سرویس باز و فعال کنید. معرفی شماره به سایت پس از ورود، مجوز جداگانهٔ `phone` می‌خواهد.
3. از بک‌اند همان سایت درخواست‌های زیر را با HTTPS، هدر `Authorization: Service portal:<secret>` و JSON بفرستید. کلید سرویس روی سرور بماند. فرم خودتان باید کنترل CSRF و محدودیت ارسال مجدد داشته باشد.

**گام اول، درخواست کد**

```http
POST /api/auth.php?action=sms_request
Authorization: Service portal:<secret>
Content-Type: application/json

{"phone":"+989121112233"}
```

قالب داخلی `09121112233` و پیش‌شماره‌های `+98`، `0098` و `98`، ارقام فارسی و عربی، فاصله و خط تیره پذیرفته می‌شوند.

```json
{"success":true,"request_id":"0123456789abcdef0123456789abcdef0123456789abcdef","expires_in":180,"retry_after":60}
```

مقدار `request_id` را در نشست سمت سرور و متصل به همان مرورگر نگه دارید. این شناسه با هدر پیگیری `X-Request-ID` فرق دارد. برای حفظ حریم خصوصی، پاسخ عمومی در صورت ناشناس بودن شماره، محدودیت ارسال یا خطای تحویل هم یکسان است. متن مناسب فرم «اگر این شماره در حساب ونوکس ثبت شده باشد، پیامک ورود را دریافت می‌کنید.» است. علت توقف ارسال را با `X-Request-ID` در «مدیریت SSO ← رویدادها» بررسی کنید. دفتر پیامک‌ها برای درخواست‌هایی است که به درگاه ارسال رسیده‌اند.

تا ۶۰ ثانیه دکمهٔ ارسال مجدد را غیرفعال کنید و شناسهٔ معتبر را با پاسخ یک درخواست زودهنگام جایگزین نکنید. برای هر شماره حداکثر چهار درخواست در ۱۵ دقیقه و برای هر سرویس حداکثر هزار درخواست در ده دقیقه مجاز است. صدور کد تازه برای همان حساب و سرویس، کد قبلی را باطل می‌کند. مهلت تماس با سرور را برای ارسال پیامک حداقل ۲۵ ثانیه در نظر بگیرید.

**گام دوم، بررسی کد و دریافت توکن**

```http
POST /api/auth.php?action=sms_verify
Authorization: Service portal:<secret>
Content-Type: application/json

{"request_id":"0123456789abcdef0123456789abcdef0123456789abcdef","code":"123456"}
```

کد شش‌رقمی را رشته بفرستید. هر درخواست تا سه دقیقه و حداکثر پنج تلاش اعتبار دارد. اگر پاسخ `401` با `error_code=OTP_REQUIRED` بود، همان `request_id` و `code` را همراه فیلد مستقل `otp` برای رمزساز یا کد بازیابی دوباره ارسال کنید. پس از ورود موفق، کد مصرف می‌شود. در صورت الزام MFA برای سرویس، حساب فاقد عامل دوم اجازهٔ ورود ندارد.

برای ورود خودکار در سایت‌های دیگر، ابتدا بررسی بخش ۴ را انجام دهید و شیء `browser_handoff` بخش ۵ را به بدنهٔ `sms_verify` اضافه کنید. پاسخ موفق همان `user` و `token_data` ورود عادی است. با handoff، ادامهٔ بخش ۶ را اجرا کنید. در اتصال مستقیم API، بعد از دریافت توکن از بخش ۷ ادامه دهید. خروج کاربر همچنان سراسری است.

| وضعیت | اقدام |
|---|---|
| ۴۰۰ | قالب موبایل یا نوع فیلدهای درخواست را بررسی کنید |
| ۴۰۱ | کد نامعتبر، منقضی، مصرف‌شده، تلاش بیش از حد یا نیاز به عامل دوم |
| ۴۰۳ | کلید و مجوز سرویس یا گزینهٔ ورود پیامکی را بررسی کنید |
| ۴۰۵ | هر دو درخواست باید POST باشند |
| ۵۰۳ | وضعیت ماژول، ارسال، کلید و قالب پیامک را بررسی کنید |

**استفاده از کلاس PHP همراه سند**

پس از دریافت `browser_challenge` در مسیر مهمان، این دو مسیر را در بلوک POST نمونهٔ بخش ۸ بعد از بررسی CSRF قرار دهید. قالب `sms.php` متعلق به سایت شماست. فرم شماره را با فیلد `phone` به مسیر اول و فرم کد را با `code` و در صورت نیاز `otp` به مسیر دوم بفرستید. در خطاها پیام عمومی نشان دهید. در `restart` به بررسی نشست، در `expired` به درخواست مجدد و در `OTP_REQUIRED` به دریافت عامل دوم بروید.

```php
if ($path === '/sms/request') {
    $reply = $auth->requestSms((string)($_POST['phone'] ?? ''));
    require '../views/sms.php';
    exit;
}
if ($path === '/sms/verify') {
    $reply = $auth->submit('sms_verify', $_POST);
    if (isset($reply['error'])) {
        require '../views/sms.php';
        exit;
    }
    require '../views/transfer.php';
    exit;
}
```

### ورود با کد ایمیل یا لینک یک‌بارمصرف

این قابلیت برای سرویس‌های مدیریت‌شده به‌صورت پیش‌فرض خاموش است. در صورت نیاز «فرم داخلی» و «ورود با ایمیل تأییدشده» را روشن و SMTP بازیابی را پیکربندی کنید. هر دو درخواست با هدر Service و POST JSON به همان API احراز هویت می‌روند. این جریان با کد بازنشانی رمز تفاوت دارد.

1. `action=email_request` را با `{"email":"customer@example.com","redirect_uri":"https://portal.example.com/auth/callback"}` بفرستید. `request_id` تصادفی پاسخ را در نشست سمت سرور همان مرورگر نگه دارید. برای حفظ حریم خصوصی پاسخ موفق تضمین تحویل ایمیل نیست.
2. کاربر دارای ایمیل تأییدشده، کد هشت‌رقمی و لینک همان callback با بخش `#venux_login=...` می‌گیرد. برای لینک، در صفحهٔ callback خودتان، قبل از هر ریدایرکت معمولی، fragment را با JavaScript بخوانید، با `history.replaceState` پاک کنید و پس از تأیید صریح کاربر با POST و CSRF به بک‌اند خودتان تحویل دهید. لینک در همان مرورگر دارای درخواست اولیه کار می‌کند. در دستگاه دیگر از کد در فرم اولیه استفاده کنید.
3. `action=email_verify` را با `request_id` ذخیره‌شده، `proof` برابر کد رشته‌ای یا مقدار ۶۴ کاراکتری لینک، و در صورت نیاز `otp` عامل دوم و `browser_handoff` بخش ۵ فراخوانی کنید. در صورت موفقیت از مرحلهٔ ۶ ادامه دهید. کد و لینک پنج دقیقه و با مجموع شش تلاش معتبرند. مصرف یکی دیگری را باطل می‌کند. نمونهٔ کلاس PHP مسیر رمز را اجرا می‌کند و برای این روش از قرارداد مستقیم بالا استفاده کنید.

### بازیابی رمز در فرم اختصاصی

در صورت فعال بودن ماژول بازیابی، هر سه درخواست زیر JSON و POST به `/forgot_password.php` هستند. در هر گام موفقیت پاسخ را بررسی کنید. پاسخ مرحلهٔ اول برای حفظ حریم خصوصی وجود حساب را تأیید نمی‌کند.

1. `{"action":"request_otp","identifier":"customer@example.com","channel":"auto"}` را بفرستید و `request_id` را در سمت سرور نگه دارید. کانال می‌تواند با توجه به تنظیمات Core برابر `email` یا `sms` باشد.
2. کد کاربر را در `{"action":"verify_otp","request_id":123,"code":"012345"}` بفرستید. شناسهٔ واقعی مرحلهٔ اول را جایگزین کنید و `reset_token` را در نشست سمت سرور بگذارید.
3. `{"action":"complete_reset","reset_token":"<token>","new_password":"<password>"}` را ارسال کنید. پس از موفقیت وضعیت محلی را پاک کنید و فرایند ورود تازه را آغاز کنید. بازنشانی رمز تمام نشست‌های قبلی را باطل می‌کند.

## ۶. ساخت کوکی مشترک بدون صفحهٔ آماده

توکن را در سرور در حالت در انتظار نگه دارید. از صفحهٔ همان مبدأ callback فرم مخفی را به `https://core.venuxserver.com/sso_session.php` با POST معمولی مرورگر و `application/x-www-form-urlencoded` ارسال کنید. فیلدهای فرم فقط `handoff_code`، `redirect_uri` و `state` هستند. در این مرحله `Referrer-Policy: origin` و مجوز CSP برای `form-action https://core.venuxserver.com` لازم است. در صورت استفاده از CSP برای اسکریپت، ارسال خودکار را با فایل جاوااسکریپت هم‌مبدأ انجام دهید.

Core مبدأ، کوکی اتصال، کد یک‌بارمصرف، سرویس و state را بررسی می‌کند. پس از ۳۰۳ به callback، state را دوباره کنترل کنید. در `session=created` توکن در انتظار را بررسی و نشست سایت را نهایی کنید. در `error=invalid_handoff` فرایند قبلی را کنار بگذارید و بررسی اولیه را به انتخاب کاربر تکرار کنید. مسدود شدن کوکی یا عبور از ۹۰ ثانیه ممکن است این مرحله را متوقف کند.

## ۷. محافظت از صفحات و خروج سراسری

```bash
curl -sS -X POST 'https://core.venuxserver.com/api/auth.php?action=verify_token' \
  -H "Authorization: Bearer $VENUX_USER_TOKEN" -H 'Content-Type: application/json' -d '{}'
```

در هر درخواست محافظت‌شده موفقیت پاسخ، تطابق `client_id` و هویت `user.uuid` را بررسی کنید. کلید ارتباط با کاربر محلی UUID است. برای نمایش ایمیل، تلفن یا موجودی، وجود فیلد را بررسی کنید. پاسخ ۴۰۱ را با پاک کردن وضعیت محلی و بازگشت به حالت مهمان مدیریت کنید. در timeout، خطای ۵xx یا JSON خراب دسترسی را موقتاً ببندید و امکان تلاش مجدد بدهید. برای اتصال‌های طولانی مانند WebSocket اعتبار را دوره‌ای و قبل از عملیات حساس دوباره بررسی کنید.

```bash
curl -sS -X POST 'https://core.venuxserver.com/api/auth.php?action=logout' \
  -H "Authorization: Bearer $VENUX_USER_TOKEN" -H 'Content-Type: application/json' -d '{}'
```

دکمهٔ «خروج از همهٔ سایت‌ها و دستگاه‌ها» فقط با POST و CSRF معتبر عمل کند. ابتدا درخواست خروج را به Core بفرستید. Core در یک تراکنش همهٔ توکن‌ها، نشست‌های مرورگر و کدهای ورود و handoff این حساب را حذف می‌کند. سپس داده‌های محلی حساب را پاک و شناسهٔ نشست سایت را تعویض کنید.

- `{"success":true,"scope":"global","revoked":true}` یعنی ابطال سراسری انجام شد.
- `revoked=false` یعنی اعتبارنامهٔ ارائه‌شده قبلاً باطل، ناشناخته یا منقضی بوده است. با این پاسخ نمی‌توان ابطال نشست تازه‌ای را ادعا کرد. در صورت نیاز به خروج از نشست‌های دیگر، کاربر باید با اعتبارنامهٔ معتبر دوباره اقدام کند.
- در قطعی، توکن را برای تکرار امن درخواست روی سرور حفظ کنید. تا تأیید پاسخ، موفقیت نمایش ندهید. اگر پاسخ موفق قبلی گم شود، تکرار همان درخواست به نشست‌های تازه آسیب نمی‌زند.

کوکی سایت دیگر در مرورگر ممکن است تا بازدید بعدی باقی بماند. بررسی سمت سرور تعیین می‌کند آیا دسترسی همچنان معتبر است. هر سایتی که فقط نشست محلی را می‌خواند باید این کنترل را به middleware خود اضافه کند.

## ۸. نمونهٔ اتصال PHP با فرم‌های خودتان

فایل `VenuxIdentity.php` را بیرون از ریشهٔ عمومی سایت نگه دارید. به PHP 8.3، افزونهٔ cURL، گواهی‌های معتبر TLS و فضای نشست سمت سرور نیاز دارید. در نمونه، تمام مسیرهای زیر به کنترلر سایت خودتان می‌رسند. از نام‌های دلخواه برای فایل‌های قالب استفاده کنید.

```php
<?php
require dirname(__DIR__).'/private/VenuxIdentity.php';
session_name('__Host-portal');
session_start([
    'cookie_secure'=>true, 'cookie_httponly'=>true, 'cookie_samesite'=>'Lax',
    'cookie_path'=>'/', 'cookie_domain'=>'', 'use_strict_mode'=>true, 'use_only_cookies'=>true,
]);
$auth = new VenuxIdentity('portal','https://portal.example.com/auth/callback',getenv('VENUX_SECRET'));
$csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$path = parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
function go(string $path): never {
    header('Location: '.$path,true,303);
    exit;
}
try {
    if ($method==='POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf,$_POST['csrf'])) {
            http_response_code(403);
            exit;
        }
        if ($path==='/logout') {
            $revoked = $auth->logout();
            $_SESSION = ['checked'=>true, 'logout_confirmed'=>$revoked];
            go('/');
        }
        if ($path==='/login' || $path==='/register') {
            $reply = $auth->submit($path==='/login'?'login':'register',$_POST);
            if (isset($reply['error'])) {
                $error = $reply['error'];
                require '../views/auth.php';
                exit;
            }
            require '../views/transfer.php';
            exit;
        }
        http_response_code(404);
        exit;
    }
    if ($path==='/auth/callback') {
        $state = $auth->callback($_GET);
        $_SESSION['checked'] = true;
        if ($state==='authenticated') {
            unset($_SESSION['csrf']);
            go('/dashboard');
        }
        if ($state==='guest') go('/');
        go('/auth/retry');
    }
    if ($path==='/auth/start') $auth->start();
    if ($path==='/auth/retry') {
        require '../views/retry.php';
        exit;
    }
    $user = $auth->user();
    if (!$user && empty($_SESSION['checked'])) $auth->start();
    if (!$user) {
        require '../views/auth.php';
        exit;
    }
    require '../views/dashboard.php';
} catch (DomainException $e) {
    http_response_code(400);
    require '../views/retry.php';
} catch (RuntimeException | JsonException $e) {
    http_response_code(503);
    require '../views/retry.php';
}
```

در قالب `auth.php` فرم خودتان را با `method="post"`، مسیر `/login`، ورودی‌های `identifier` و `password` و فیلد مخفی `csrf` بسازید. برای `OTP_REQUIRED` فیلد `otp` را اضافه کنید. در ثبت‌نام مسیر `/register` و فیلدهای بخش ۵ را به‌کار ببرید. وقتی `restart`، `handoff_failed` یا انقضای نشست رخ داد، لینک `/auth/start` را نمایش دهید. قالب خروج نیز فقط مسیر POST بخش ۷ و فیلد csrf را نیاز دارد. مقادیر چاپی را با `htmlspecialchars` escape کنید.

محتوای `transfer.php` روی سایت مقصد

```php
<form id="transfer" method="post" action="https://core.venuxserver.com/sso_session.php">
    <?php foreach ($reply['fields'] as $name=>$value): ?>
        <input type="hidden" name="<?= htmlspecialchars($name,ENT_QUOTES,'UTF-8') ?>"
            value="<?= htmlspecialchars($value,ENT_QUOTES,'UTF-8') ?>">
    <?php endforeach ?>
    <noscript><button>تکمیل ورود</button></noscript>
</form>
<script src="/transfer.js" defer></script>
```

محتوای `/transfer.js`

```js
document.getElementById('transfer').submit();
```

نمونه از کلیدهای `vn_token`، `vn_flow` و `vn_binding` در نشست استفاده می‌کند. در backend چندسروری از محل مشترک نشست استفاده کنید. در دامنه‌های متفاوت، SameSite=Lax برای نشست سایت و callback سطح‌بالا مناسب است. هیچ‌گاه توکن، secret یا رمز عبور را به localStorage، رشتهٔ URL، دادهٔ تحلیلی یا قالب ارسال نکنید.

## ۹. وب‌هوک و خروج از اتصال‌های طولانی

در پنل رویدادهای موردنیاز را انتخاب کنید. `session.revoked_all` برای ابطال سراسری، `auth.login` برای صدور دسترسی سرویس، `user.created`، `user.updated`، `user.password_changed`، `auth.mfa_enabled` و `auth.mfa_disabled` برای مسیرهای حساب پشتیبانی می‌شوند. اعلان به سرویس مرتبط دارای توکن فعال فرستاده می‌شود. `test` از دکمهٔ آزمایش پنل صادر می‌شود.

پردازشگر `scripts/process_operations.php` در هر اجرا حداکثر پنج ارسال آماده را پردازش می‌کند. مقصد باید DNS عمومی IPv4 و گواهی معتبر داشته باشد و مستقیم پاسخ ۲xx دهد. زمان درخواست چهار ثانیه، فاصلهٔ تلاش‌ها ده دقیقه و سقف تلاش خودکار شش بار است. تاریخچهٔ تحویل تا ۳۰ روز و رخدادهای پنل تا ۹۰ روز نگهداری می‌شوند.

```json
{"id":123,"client_id":"portal","subject":"<uuid>","event":"session.revoked_all","created_at":"2026-12-22 12:00:00"}
```

نمونهٔ اعتبارسنجی PHP با همان کلید سرویس، روی بایت‌های خام درخواست

```php
$raw = file_get_contents('php://input');
$time = $_SERVER['HTTP_X_VENUX_TIME'] ?? '';
$signature = $_SERVER['HTTP_X_VENUX_SIGNATURE'] ?? '';
$secret = getenv('VENUX_SECRET');
$key = hash('sha256','webhook:'.hash('sha256',$secret),true);
if (!ctype_digit($time) || abs(time()-(int)$time)>300 ||
    !hash_equals(hash_hmac('sha256',$time.'.'.$raw,$key),$signature)) {
    http_response_code(403);
    exit;
}
$event = json_decode($raw,true,16,JSON_THROW_ON_ERROR);
if ($event['client_id']!=='portal') {
    http_response_code(403);
    exit;
}
// Persist once per (client_id, id) before acknowledging.
```

در تراکنش، دریافت را با کلید یکتای `(client_id,id)` ذخیره کنید و برای تکرار همان اعلان پاسخ ۲xx بدهید. برای `session.revoked_all` دسترسی‌های محلی مربوط به UUID را دوباره از Core استعلام و نشست‌های نامعتبر را پاک کنید تا پیام تأخیری نشست تازه را از بین نبرد. اگر فرایند ذخیره نشد، ۵xx بدهید. برای test حسابی را تغییر ندهید. پس از تعویض کلید، اعتبارسنجی امضا را هم به‌روز کنید.

## ۱۰. اتصال اختیاری OpenID Connect

جریان اصلی این سند مستقل از کلید امضای OIDC است. برای استفاده از OIDC، مدیر میزبان باید مسیر یک فایل PEM خصوصی RSA با طول حداقل ۲۰۴۸ بیت را بیرون از webroot با متغیر `VENUX_OIDC_KEY_FILE` در اختیار PHP بگذارد. برای ایجاد کلید روی سرور با مجوز محدود می‌توان از `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out venux-oidc.pem` در پوشهٔ خصوصی با `umask 077` استفاده کرد. این نسخه فقط یک کلید فعال دارد. تغییر آن روی اعتبارسنجی توکن‌های قبلی اثر می‌گذارد.

- Issuer برابر `https://core.venuxserver.com` است. متادیتا در `/.well-known/openid-configuration` و `/api/oidc.php?action=discovery` قرار دارد.
- مسیر `authorize` برای نشست موجود و `prompt=none` طراحی شده است. پارامترها شامل `response_type=code`، `client_id`، `redirect_uri`، `scope=openid profile`، `nonce`، `state`، `code_challenge` و `code_challenge_method=S256` هستند. در صورت مجاز بودن می‌توانید `email` و `phone` اضافه کنید. اگر `login_required` برگشت، ابتدا با فرم سایت و مراحل ۴ تا ۶ نشست بسازید و سپس درخواست جدید بفرستید.
- روی `token` از POST فرم URL-encoded با `grant_type=authorization_code`، `client_id`، `client_secret`، `code`، `redirect_uri` و `code_verifier` استفاده کنید. کد این مسیر با کد `api/auth.php` قابل تعویض نیست. خروجی شامل `id_token`، `access_token`، `expires_in`، `scope` و `token_type` است.
- از کتابخانهٔ معتبر OIDC برای بررسی امضای RS256 با `jwks`، مقدار `kid`، issuer، audience، انقضا و nonce استفاده کنید. اعتبار ID token پنج دقیقه است. برای خواندن هویت `userinfo` را با Bearer access_token فراخوانی کنید. `sub` همان UUID کاربر است.
- برای `introspect` و `revoke` فیلدهای `client_id`، `client_secret` و `token` را به شکل فرم بفرستید. اولی `active` را گزارش می‌کند. دومی با توکن معتبر متعلق به سرویس تمام نشست‌های حساب را باطل می‌کند. توکن نامعتبر یا متعلق به سرویس دیگر اثری ندارد. از توکن هویت به‌عنوان مجوز دسترسی دائمی استفاده نکنید.
- این پیاده‌سازی برای سرویس‌های داخلی ثبت‌شده و Code Flow با نشست موجود است. مسیر تعاملی رضایت شخص ثالث، refresh token و ثبت پویای کلاینت ارائه نمی‌شود. مرجع پروتکل [OpenID Connect Core](https://openid.net/specs/openid-connect-core-1_0.html) و [توصیه‌های امنیتی OAuth](https://www.rfc-editor.org/rfc/rfc9700.html) است.

## ۱۱. خطایابی و پذیرش

| نتیجه | اقدام |
|---|---|
| ۴۰۰ در بررسی اولیه | تطبیق دقیق callback، طول state و محاسبهٔ S256 را بررسی کنید |
| ۴۰۱ در درخواست Service | فعال بودن سرویس، فرم داخلی، عبور Authorization از وب‌سرور و کلید جاری را بررسی کنید |
| ۴۰۰ هنگام exchange | verifier، مصرف قبلی، تغییر تنظیمات یا انقضای ۹۰ ثانیه را بررسی کنید |
| ۴۰۳ در handoff | مبدأ POST باید دقیقاً مبدأ callback باشد. ارسال از backend یا Origin تهی پذیرفته نمی‌شود |
| ۴۰۵ | برای درخواست تغییردهنده POST لازم است |
| ۵۰۳ در OIDC | مسیر کلید، دسترسی خواندن PHP و افزونهٔ OpenSSL را بررسی کنید |
| وقفه در اعلان | آخرین اجرای Cron، DNS، پاسخ وب‌هوک و صف تحویل پنل را ببینید |

برای بررسی یک توکن در پنل، روی سرور خودتان با `hash('sha256',$token)` اثر انگشت را بسازید و فقط خروجی ۶۴ کاراکتری آن را در «نشست‌های سرویس‌ها» وارد کنید. توکن خام را به پشتیبانی ندهید.

پیش از فعال‌سازی، با دو سایت آزمایشی A و B و دو دستگاه این مراحل را انجام دهید.

1. یک کاربر مهمان در A فقط یک بار بررسی شود و فرم خود A را ببیند. ثبت‌نام و ورود عادی و سپس ورود با TOTP را امتحان کنید.
2. در همان مرورگر B باید با بررسی بی‌صدا و تبادل PKCE شناسهٔ یکسان بگیرد. B نباید اطلاعاتی فراتر از تنظیمات خودش دریافت کند.
3. کد را دوباره مصرف کنید و state یا verifier را عوض کنید. هیچ نشست تازه‌ای نباید ایجاد شود.
4. روی دستگاه دوم هم وارد شوید. از A خروج سراسری بزنید. مرورگر B، دستگاه دوم، توکن قبلی و کدهای در انتظار باید در درخواست بعدی رد شوند. حساب آزمایشی دیگری باید فعال بماند.
5. پس از ورود تازه، درخواست خروج قدیمی را تکرار کنید. نشست جدید باید فعال بماند.
6. قطع دسترسی Core، وب‌هوک تکراری، تعویض کلید و تعلیق سرویس را در محیط تست بررسی کنید.

## ۱۲. یادداشت استقرار Core

در صورتی که فقط مهاجرت‌های `20261224_sso.sql` و `20261225_sms_login.sql` یا یکی از آن‌ها در انتظار باشد، Deploy موارد لازم را قبل از انتقال فایل‌ها اعمال می‌کند. این مهاجرت جدول‌های جدید می‌سازد. اگر مهاجرت قدیمی‌تری باقی مانده باشد، مطابق README ابتدا روند معمول ارتقا را تکمیل کنید. اجرای Cron موجود برای صف لازم است. برای Passkey روی دامنهٔ Core از OpenSSL، مرورگر دارای WebAuthn و کتابخانهٔ [lbuchs/WebAuthn نسخهٔ ۲٫۲٫۰](https://github.com/lbuchs/WebAuthn/tree/v2.2.0) با مجوز MIT استفاده شده است. کلید عبور روی مبدأ Core ثبت می‌شود و سایت‌های دیگر از نشست مشترک حاصل استفاده می‌کنند.
