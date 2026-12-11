<?php
/**
 * Venux Core - Official API Documentation & Integration Hub
 * مستندات جامع، فهرست اندپوینت‌های وب‌سرویس، پارامترها، جریان‌های SSO و نمونه‌کدهای آماده
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
$pageTitle = 'مستندات رسمی و راهنمای API هسته ونوکس';
$currentPage = 'api_docs.php';

require_once __DIR__ . '/layout_header.php';

$coreBaseUrl = htmlspecialchars(rtrim(getenv('VENUX_CORE_BASE_URL') ?: 'https://core.venuxserver.com', '/'), ENT_QUOTES, 'UTF-8');
?>

<!-- هدر مستندات و نشان‌های فنی -->
<div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
    <div>
        <h2 class="text-lg font-black text-slate-800 dark:text-slate-100 mb-1">مستندات رسمی، راهنمای API و کتابچه‌های PDF</h2>
        <span class="text-xs text-slate-500 dark:text-slate-400">پروتکل RESTful با خروجی استاندارد JSON و ساختار کاملاً بهینه‌شده برای توسعه‌دهندگان و مدل‌های هوش مصنوعی (AI)</span>
    </div>

    <div class="flex items-center gap-2">
        <span class="px-3 py-1 rounded-full text-xs font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 font-mono">
            REST API v2.0
        </span>
        <span class="px-3 py-1 rounded-full text-xs font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 font-mono">
            Bearer Token
        </span>
    </div>
</div>

<!-- باکس‌های اختصاصی دانلود کتابچه‌های راهنما و PDF -->
<div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-8">
    
    <!-- کارت کتابچه ۱: مستندات API -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm relative overflow-hidden">
        <div class="absolute top-0 right-0 left-0 h-1 bg-blue-500"></div>
        <div class="flex items-center gap-3 mb-3">
            <div class="w-10 h-10 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
            </div>
            <div>
                <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">کتابچه جامع مستندات API</h3>
                <span class="text-[11px] font-bold text-blue-600 dark:text-blue-400">ویژه برنامه‌نویسان و هوش مصنوعی (AI)</span>
            </div>
        </div>
        <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-5">
            شامل تمامی اندپوینت‌ها، پارامترهای ورودی، ساختار JSON خروجی، جریان SSO Redirect، نمونه‌کدهای آماده به ۴ زبان و اسکیمای هوش مصنوعی.
        </p>
        <div class="flex items-center gap-2">
            <a href="export_pdf.php?doc=api&print=1" target="_blank" class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-sm transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                دانلود و چاپ PDF
            </a>
            <a href="export_pdf.php?doc=api&download=md" class="px-3.5 py-2.5 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition" title="دانلود سورس مارک‌داون">
                Markdown
            </a>
        </div>
    </div>

    <!-- کارت کتابچه ۲: تشریح معماری و کدهای Core -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm relative overflow-hidden">
        <div class="absolute top-0 right-0 left-0 h-1 bg-purple-500"></div>
        <div class="flex items-center gap-3 mb-3">
            <div class="w-10 h-10 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/></svg>
            </div>
            <div>
                <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">کتابچه معماری و تحلیل سورس Core</h3>
                <span class="text-[11px] font-bold text-purple-600 dark:text-purple-400">تحلیل عمیق سورس‌کدها، دیتابیس و امنیت</span>
            </div>
        </div>
        <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-5">
            تشریح کامل ساختار پوشه‌ها و فایل‌ها، جداول دیتابیس، سیستم دفترکل مالی تغییرناپذیر، چرخه حیات ماژول‌ها و پروتکل‌های امنیتی هسته.
        </p>
        <div class="flex items-center gap-2">
            <a href="export_pdf.php?doc=code&print=1" target="_blank" class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold bg-purple-600 hover:bg-purple-700 text-white shadow-sm transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                دانلود و چاپ PDF
            </a>
            <a href="export_pdf.php?doc=code&download=md" class="px-3.5 py-2.5 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition" title="دانلود سورس مارک‌داون">
                Markdown
            </a>
        </div>
    </div>

</div>

<!-- جریان هدایت خودکار SSO -->
<div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm mb-8">
    <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
        <div class="flex items-center gap-3">
            <div class="w-9 h-9 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
            </div>
            <div>
                <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">جریان احراز هویت یکپارچه (SSO Redirect Flow)</h3>
                <p class="text-xs text-slate-400">مخصوص وب‌سایت‌ها و پلتفرم‌های متصل به هسته ونوکس</p>
            </div>
        </div>
        <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 font-mono">
            SSO Protocol
        </span>
    </div>

    <div class="space-y-4 text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
        <p>
            کاربر در هسته ونوکس وارد یا ثبت‌نام می‌کند و با کد یک‌بارمصرف به نشانی ثبت‌شده سرویس برمی‌گردد.
        </p>

        <div class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 space-y-2">
            <b class="text-slate-800 dark:text-slate-200 block">گام ۱: هدایت کاربر به صفحه لاگین یا ثبت‌نام Core</b>
            <code class="block p-2.5 rounded-lg bg-slate-900 text-cyan-400 font-mono text-[11px] text-left break-all" dir="ltr">
                <?= $coreBaseUrl; ?>/user_login.php?redirect_uri=https%3A%2F%2Fyour-site.com%2Fcallback.php&amp;state=RANDOM_STATE_FROM_YOUR_SESSION
            </code>
        </div>

        <div class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 space-y-2">
            <b class="text-slate-800 dark:text-slate-200 block">گام ۲. دریافت کد در صفحه بازگشت سرویس</b>
            <code class="block p-2.5 rounded-lg bg-slate-900 text-emerald-400 font-mono text-[11px] text-left break-all" dir="ltr">
                https://your-site.com/callback.php?code=7f9a8b2c4e...&amp;state=RANDOM_STATE_FROM_YOUR_SESSION
            </code>
        </div>

        <div class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800 space-y-1">
            <b class="text-slate-800 dark:text-slate-200 block">گام ۳. تبادل کد از سرور سرویس</b>
            <p>پس از بررسی <code>state</code>، کد و نشانی دقیق بازگشت را با اعتبارنامه سرویس به <code>POST /api/auth.php?action=exchange_code</code> بفرستید. سپس از توکن دریافتی برای <code>verify_token</code> استفاده کنید.</p>
        </div>
    </div>
</div>

<!-- فهرست کامل اندپوینت‌های وب‌سرویس -->
<h3 class="text-base font-bold text-slate-800 dark:text-slate-100 mb-4">فهرست و راهنمای تفصیلی اندپوینت‌های API</h3>

<div class="space-y-4 mb-8">

    <!-- اندپوینت ۱: صدور فاکتور ۱۰ دقیقه‌ای -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
        <div class="p-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-blue-50/40 dark:bg-blue-900/10">
            <div class="flex items-center gap-3">
                <span class="px-2 py-0.5 rounded text-[11px] font-mono font-bold bg-blue-600 text-white">POST</span>
                <code class="text-xs font-mono font-bold text-slate-800 dark:text-slate-200" dir="ltr">/api/invoices.php?action=create</code>
            </div>
            <span class="text-xs font-bold text-blue-600 dark:text-blue-400">صدور فاکتور ۱۰ دقیقه‌ای زرین‌پال</span>
        </div>
        <div class="p-5 text-xs text-slate-600 dark:text-slate-400 space-y-3">
            <p>ایجاد فاکتور پرداخت با مهلت ۱۰ دقیقه و صدور شناسه درگاه Authority.</p>
            <div class="overflow-x-auto">
                <table class="w-full text-right text-[11px]">
                    <thead>
                        <tr class="border-b border-slate-100 dark:border-slate-800 text-slate-400">
                            <th class="py-1.5 px-3">فیلد</th>
                            <th class="py-1.5 px-3">نوع</th>
                            <th class="py-1.5 px-3">الزامی</th>
                            <th class="py-1.5 px-3">توضیح</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr><td class="py-1.5 px-3 font-mono">amount_irr</td><td class="py-1.5 px-3">integer</td><td class="py-1.5 px-3 text-rose-500 font-bold">بله</td><td class="py-1.5 px-3">حداقل ۱۰٬۰۰۰ ریال، مضرب ۱۰</td></tr>
                        <tr><td class="py-1.5 px-3 font-mono">description</td><td class="py-1.5 px-3">string</td><td class="py-1.5 px-3 text-slate-400">خیر</td><td class="py-1.5 px-3">شرح یا عنوان فاکتور</td></tr>
                        <tr><td class="py-1.5 px-3 font-mono">callback_url</td><td class="py-1.5 px-3">string</td><td class="py-1.5 px-3 text-rose-500 font-bold">بله</td><td class="py-1.5 px-3">آدرس بازگشت پس از پرداخت</td></tr>
                        <tr><td class="py-1.5 px-3 font-mono">client_order_id</td><td class="py-1.5 px-3">string</td><td class="py-1.5 px-3 text-slate-400">شرطی</td><td class="py-1.5 px-3">شناسه سفارش و کلید تکرار در صورت نبود <code>Idempotency-Key</code></td></tr>
                    </tbody>
                </table>
            </div>
            <pre class="p-3 rounded-xl bg-slate-900 text-cyan-400 font-mono text-[11px] text-left overflow-x-auto" dir="ltr">{
  "success": true,
  "invoice_num": "INV-20261109-1425",
  "authority": "A0000000000000000000000123456789",
  "amount_irr": 1800000,
  "amount_toman": 180000,
  "expires_at": "2026-11-09 14:35:00",
  "payment_url": "<?= $coreBaseUrl; ?>/pay.php?invoice=INV-20261109-1425"
}</pre>
        </div>
    </div>

    <!-- اندپوینت ۲: استعلام وضعیت فاکتور -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
        <div class="p-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-emerald-50/40 dark:bg-emerald-900/10">
            <div class="flex items-center gap-3">
                <span class="px-2 py-0.5 rounded text-[11px] font-mono font-bold bg-emerald-600 text-white">GET / POST</span>
                <code class="text-xs font-mono font-bold text-slate-800 dark:text-slate-200" dir="ltr">/api/invoices.php?action=status</code>
            </div>
            <span class="text-xs font-bold text-emerald-600 dark:text-emerald-400">استعلام وضعیت فاکتور و کد رهگیری</span>
        </div>
        <div class="p-5 text-xs text-slate-600 dark:text-slate-400 space-y-3">
            <p>پارامترها: <code>invoice_num</code> یا <code>authority</code></p>
            <pre class="p-3 rounded-xl bg-slate-900 text-emerald-400 font-mono text-[11px] text-left overflow-x-auto" dir="ltr">{
  "success": true,
  "invoice_num": "INV-20261109-1425",
  "amount_irr": 1800000,
  "status": "paid",
  "payment_ref_id": "84729103",
  "is_expired": false
}</pre>
        </div>
    </div>

    <!-- اندپوینت ۳: اعتبارسنجی توکن کاربر -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
        <div class="p-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-purple-50/40 dark:bg-purple-900/10">
            <div class="flex items-center gap-3">
                <span class="px-2 py-0.5 rounded text-[11px] font-mono font-bold bg-purple-600 text-white">GET / POST</span>
                <code class="text-xs font-mono font-bold text-slate-800 dark:text-slate-200" dir="ltr">/api/auth.php?action=verify_token</code>
            </div>
            <span class="text-xs font-bold text-purple-600 dark:text-purple-400">احراز هویت توکن و موجودی کیف پول</span>
        </div>
        <div class="p-5 text-xs text-slate-600 dark:text-slate-400 space-y-3">
            <p>ارسال توکن از طریق هدر <code>Authorization: Bearer &lt;token&gt;</code> یا پارامتر <code>token</code>.</p>
            <pre class="p-3 rounded-xl bg-slate-900 text-purple-300 font-mono text-[11px] text-left overflow-x-auto" dir="ltr">{
  "success": true,
  "user": {
    "id": 14,
    "username": "gamer_pro",
    "display_name": "امیررضا صادقی",
    "phone": "09121234567",
    "balance_irr": 2500000
  }
}</pre>
        </div>
    </div>

    <!-- اندپوینت ۴: ارسال پیامک -->
    <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
        <div class="p-4 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between bg-cyan-50/40 dark:bg-cyan-900/10">
            <div class="flex items-center gap-3">
                <span class="px-2 py-0.5 rounded text-[11px] font-mono font-bold bg-cyan-600 text-white">POST</span>
                <code class="text-xs font-mono font-bold text-slate-800 dark:text-slate-200" dir="ltr">/api/sms.php?action=send_otp</code>
            </div>
            <span class="text-xs font-bold text-cyan-600 dark:text-cyan-400">ارسال OTP با الگوی کاوه‌نگار (عبور از بلک‌لیست)</span>
        </div>
        <div class="p-5 text-xs text-slate-600 dark:text-slate-400 space-y-3">
            <p>ارسال به اعتبارنامه سرویس با مجوز <code>sms.send</code> نیاز دارد. پارامترهای الگو <code>receptor</code>، <code>template</code>، <code>code</code> و در صورت نیاز <code>token2</code> و <code>token3</code> هستند.</p>
        </div>
    </div>

</div>

<!-- تابع آماده اتصال در PHP -->
<div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm mb-8">
    <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-4">
        <h4 class="text-xs font-bold text-slate-800 dark:text-slate-200">نمونه کد آماده اتصال به Core در PHP (cURL):</h4>
        <button type="button" onclick="copySnippet()" class="px-3 py-1 rounded-lg text-xs font-bold bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 transition">
            کپی تابع
        </button>
    </div>

    <pre id="phpSnippet" class="p-4 rounded-xl bg-slate-900 text-slate-200 font-mono text-xs text-left overflow-x-auto leading-relaxed" dir="ltr">function callVenuxCore(string $endpoint, array $data = [], ?string $token = null): ?array {
    $url = "<?= $coreBaseUrl; ?>/" . ltrim($endpoint, '/');
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($token) $headers[] = "Authorization: Bearer {$token}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res, true);
}</pre>
</div>

<script>
function copySnippet() {
    const text = document.getElementById('phpSnippet').innerText;
    navigator.clipboard.writeText(text).then(() => {
        alert('کد تابع با موفقیت کپی شد.');
    });
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
