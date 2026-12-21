# ورود دوطرفه با فرم داخلی سایت

برای سرویس‌های جدید از [راهنمای کامل API و خروج سراسری](SSO_API_FA.md) و [نمونهٔ PHP](VenuxIdentity.php) استفاده کنید. تنظیمات زیر برای سرویس‌های مبتنی بر فایل است.

Core نشانی بازگشت عمومی VStorage را با PKCE می‌پذیرد. برای کلاینت موجود `vnserver` که PKCE، مجوز تبادل و نشانی دقیق `https://new.venuxserver.com/auth/callback` را دارد، ساخت نشست از فرم فروش VPS روی همان نشانی فعال است. این مسیر از کلید سرویس موجود استفاده می‌کند. با `'first_party_browser_sso' => false` در ورودی محلی همان کلاینت می‌توانید این پیش‌فرض را غیرفعال کنید.

برای سایت‌های بعدی، یک شناسهٔ مستقل با `sso.exchange`، `sso_pkce => true` و callback دقیق HTTPS در `config/integrations.local.php` ثبت کنید. اگر سایت فقط نشست موجود را می‌خواند، کلید سرویس لازم نیست. سایت در اولین بازدید بدون نشست محلی، مرورگر را در همان پنجره به بررسی Core می‌فرستد، سپس کد را با PKCE مبادله می‌کند و نشست محلی خودش را می‌سازد. در نبود نشست Core، سایت صفحهٔ مورد نظر را در حالت مهمان نمایش می‌دهد.

## تنظیمات Core

در تنظیمات محلی کلاینت، مجوز `sso.exchange`، گزینهٔ `'sso_pkce' => true` و آدرس بازگشت دقیق در `sso_callbacks` لازم است. برای ساخت نشست Core از فرم سایت، مجوز `sso.browser_session` را اضافه کنید. برای بررسی پس‌زمینه، مبدأ دقیق سایت، برای نمونه `https://new.venuxserver.com`، باید در `sso_frame_origins` ثبت شود. مقدار شامل مسیر یا اسلش انتهایی نیست.

مسیر `sso_session.php` سیاست `frame-ancestors` خودش را ارسال می‌کند. اگر Apache یا پراکسی هدر عمومی `X-Frame-Options: SAMEORIGIN` را تنظیم می‌کند، فقط همین مسیر را مطابق `.htaccess` نمونهٔ مخزن مستثنا کنید. این قابلیت از جداول موجود `sso_codes` و `user_browser_sessions` استفاده می‌کند.

## بررسی نشست فعال Core

1. سایت `state` و جفت PKCE را تولید و به نشست محلی مرورگر متصل می‌کند. مرورگر درخواست زیر را می‌فرستد.

   `GET /sso_session.php?prompt=none&redirect_uri=...&state=...&code_challenge=...`

2. Core با پاسخ `303` به نشانی ثبت‌شده برمی‌گردد. نتیجه شامل `state` و یکی از `code`، `error=login_required` یا `error=temporarily_unavailable` است. برای کلاینت دارای مجوز ساخت نشست، `browser_challenge` هم ارسال می‌شود. سایت پس از بررسی `state` چالش را برای همان مرورگر و حداکثر ۱۵ دقیقه ذخیره می‌کند.
3. اگر کد ورود دریافت شد، بک‌اند سایت با همان قرارداد فعلی `POST /api/auth.php?action=exchange_code` و `code_verifier` کد را مبادله می‌کند. برای صفحهٔ اصلی، callback در همان iframe نتیجه را برمی‌گرداند تا سربرگ به‌روز شود. در صورت استفاده از `postMessage`، مبدأ و پنجرهٔ فرستنده را بررسی کنید. اگر بررسی شکست خورد یا نشست فعال نبود، صفحهٔ اصلی در دسترس می‌ماند.

## ساخت نشست Core پس از ورود یا ثبت‌نام با فرم سایت

1. بک‌اند سایت در همان درخواست `login` یا `register`، هدر `Authorization: Service <client-id>:<key>` و فیلد اختیاری زیر را می‌فرستد. `state` این مرحله تازه و در نشست همان مرورگر ثبت می‌شود. اگر `browser_challenge` در دسترس نیست یا قدیمی شده، ابتدا بررسی مرورگری را تکرار کنید.

   ```json
   {
     "browser_handoff": {
       "redirect_uri": "https://new.venuxserver.com/auth/callback",
       "browser_challenge": "<challenge from the Core browser check>",
       "state": "<new site-generated state>"
     }
   }
   ```

2. پاسخ موفق در کنار دادهٔ عادی ورود، `browser_handoff.code` و `browser_handoff.expires_in` را می‌دهد. اگر صدور کد شکست خورد، پاسخ موفق حساب همراه `browser_handoff_error` برمی‌گردد.
3. مرورگر از صفحه‌ای روی همان مبدأ ثبت‌شده، یک فرم سطح‌بالا با `POST /sso_session.php` به Core ارسال می‌کند. فیلدهای فرم `handoff_code`، `redirect_uri` و `state` هستند. صفحهٔ ارسال فرم می‌تواند `Referrer-Policy: origin` داشته باشد تا مرورگر مبدأ سایت را برای اعتبارسنجی POST بفرستد. توکن API در بک‌اند سایت نگه داشته می‌شود.
4. Core مبدأ POST و کوکی مرورگر را بررسی می‌کند. کد بعد از ۹۰ ثانیه یا اولین استفاده نامعتبر می‌شود. Core پس از ساخت نشست، با `state` و `session=created` به سایت برمی‌گردد. کد منقضی، مصرف‌شده یا نامنطبق با مرورگر نتیجهٔ `error=invalid_handoff` دارد. سایت فقط بعد از بررسی `state` نتیجه را به ورود آغازشده در همان مرورگر اعمال می‌کند.
