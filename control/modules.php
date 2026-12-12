<?php
/**
 * Venux Core v2.6 - Module Manager (مدیریت ماژول‌ها و اکوسیستم)
 * پایش، فعال‌سازی، غیرفعال‌سازی و مشاهده مستندات کامل ماژول‌های سیستم
 * بدون ایموجی متنی، پالت دوگانه ونوکس، آیکون‌های وکتور خطی
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

require_once __DIR__ . '/../includes/auth.php';
requireAdminAuth('../login.php');
require_once __DIR__ . '/../core/ModuleManager.php';

$pdo = getDBConnection();
$currentAdmin = getCurrentAdmin();

// پردازش دریافت مستندات از طریق AJAX
if (isset($_GET['ajax_doc'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (ob_get_length()) ob_clean();

    $modId = trim($_GET['mod'] ?? '');
    $type  = trim($_GET['type'] ?? 'usage');
    
    $doc = VenuxModuleManager::getModuleDoc($modId, $type);
    
    if ($doc !== null) {
        echo json_encode(['success' => true, 'content' => $doc], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['success' => false, 'message' => 'فایل مستندات مورد نظر برای این ماژول یافت نشد.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// پردازش تغییر وضعیت ماژول
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_module'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        header('Location: modules.php?err=csrf_error');
        exit;
    }
    if (!hasAdminPermission('settings.manage') && ($currentAdmin['role'] ?? '') !== 'super_admin') {
        header('Location: modules.php?err=access_denied');
        exit;
    }

    $moduleInput = $_POST['module_id'] ?? '';
    $modId = is_string($moduleInput) ? trim($moduleInput) : '';
    $enable = ($_POST['enable'] ?? '0') === '1';

    if ($modId === '' || !VenuxModuleManager::setModuleStatus($modId, $enable)) {
        header('Location: modules.php?err=module_save_failed', true, 303);
        exit;
    }
    header('Location: modules.php?msg=' . ($enable ? 'module_enabled' : 'module_disabled'), true, 303);
    exit;
}

$pageTitle = 'مدیریت ماژول‌ها و افزونه‌ها';
$currentPage = 'modules.php';
require_once __DIR__ . '/layout_header.php';

if (!hasAdminPermission('settings.manage') && ($currentAdmin['role'] ?? '') !== 'super_admin') {
    echo '<div class="p-4 rounded-2xl bg-red-500/10 text-red-500 font-bold text-xs">شما مجوز مدیریت ماژول‌های هسته ونوکس را ندارید.</div>';
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

$modules = VenuxModuleManager::getAvailableModules();
$totalCount = count($modules);
$activeCount = count(array_filter($modules, fn($m) => !empty($m['is_enabled'])));
$inactiveCount = $totalCount - $activeCount;

$msg = $_GET['msg'] ?? '';

// نگاشت آیکون ماژول به SVG اختصاصی
function getModuleSvgIcon($key) {
    $map = [
        'payment_zarinpal' => '<svg class="w-6 h-6 text-blue-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>',
        'sms_kavenegar'    => '<svg class="w-6 h-6 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>',
        'auth_ui'          => '<svg class="w-6 h-6 text-cyan-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>',
        'password_reset'   => '<svg class="w-6 h-6 text-amber-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path></svg>'
    ];
    return $map[$key] ?? '<svg class="w-6 h-6 text-purple-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>';
}
?>

<!-- پیام‌های وضعیت -->
<?php if ($msg === 'module_enabled'): ?>
    <div class="flex items-center gap-3 p-4 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 text-xs font-bold shadow-sm">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
        <span>ماژول مورد نظر با موفقیت فعال شد و سرویس‌های آن در دسترس قرار گرفت.</span>
    </div>
<?php elseif ($msg === 'module_disabled'): ?>
    <div class="flex items-center gap-3 p-4 rounded-2xl border border-amber-500/30 bg-amber-500/10 text-amber-600 text-xs font-bold shadow-sm">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
        <span>ماژول با موفقیت غیرفعال شد.</span>
    </div>
<?php endif; ?>

<!-- هدر بخش ماژول‌ها -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">مدیریت ماژول‌ها و افزونه‌ها</h2>
        <p class="text-xs text-[var(--text-secondary)]">معماری تفکیک‌پذیر، روشن/خاموش‌سازی آنی ماژول‌ها بدون دست‌کاری یا اختلال در هسته اصلی</p>
    </div>
    <div class="flex items-center gap-2">
        <span class="px-3 py-1 rounded-full bg-[var(--accent-vivid-soft)] text-[var(--accent-vivid)] font-bold text-xs font-mono">
            Venux Ecosystem v2.6
        </span>
    </div>
</div>

<!-- کارت‌های آمار ماژول‌ها -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
    
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">کل ماژول‌ها</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-[var(--text-primary)] font-mono"><?= number_format($totalCount); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">افزونه شناسایی‌شده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            مستقر در پوشه modules
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">ماژول‌های فعال</span>
            <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-emerald-600 font-mono"><?= number_format($activeCount); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">سرویس آماده خدمت</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            در حال پاسخگویی به کلاینت
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">ماژول‌های غیرفعال</span>
            <span class="w-8 h-8 rounded-xl bg-amber-500/10 text-amber-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"></circle><line x1="8" y1="12" x2="16" y2="12"></line></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-amber-600 font-mono"><?= number_format($inactiveCount); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">سرویس متوقف‌شده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            بدون مصرف منابع سرور
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">معماری اکوسیستم</span>
            <span class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-xl font-black text-[var(--text-primary)] font-mono">Zero Coupling</span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">ایزولاسیون کامل هسته</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            امنیت ۱۰۰٪ داده‌ها
        </div>
    </div>

</div>

<!-- شبکه نمایش ماژول‌ها -->
<div class="grid grid-cols-1 md:grid-cols-2 gap-6">
    <?php if (!VenuxModuleManager::isStatusAvailable()): ?>
        <p role="status">وضعیت ماژول‌ها موقتاً در دسترس نیست.</p>
    <?php endif; ?>
    <?php foreach ($modules as $mod): ?>
        <?php 
            $isEnabled = !empty($mod['is_enabled']);
            $version = $mod['version'] ?? '1.0.0';
            $category = $mod['category'] ?? 'عمومی';
            $moduleKey = $mod['key'];
            $settingsUrl = $mod['settings_url'] ?? '';
        ?>
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between space-y-5">
            
            <div class="space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="w-12 h-12 rounded-2xl bg-[var(--bg-surface)] border border-[var(--border-subtle)] flex items-center justify-center shrink-0">
                            <?= getModuleSvgIcon($moduleKey); ?>
                        </div>
                        <div>
                            <h3 class="font-extrabold text-sm text-[var(--text-primary)] leading-tight">
                                <?= htmlspecialchars($mod['title']); ?>
                            </h3>
                            <span class="text-[10px] text-[var(--text-muted)] font-mono">
                                <?= htmlspecialchars($moduleKey); ?> &bull; v<?= htmlspecialchars($version); ?>
                            </span>
                        </div>
                    </div>

                    <div>
                        <?php if (!$mod['status_available']): ?>
                            <span>وضعیت نامشخص</span>
                        <?php elseif ($isEnabled): ?>
                            <span class="px-3 py-1 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 border border-emerald-500/20 flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                                <span>فعال</span>
                            </span>
                        <?php else: ?>
                            <span class="px-3 py-1 rounded-full text-[10px] font-bold bg-red-500/10 text-red-500 border border-red-500/20 flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span>
                                <span>غیرفعال</span>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <p class="text-xs text-[var(--text-secondary)] leading-relaxed min-h-[44px]">
                    <?= htmlspecialchars($mod['description']); ?>
                </p>

                <div class="grid grid-cols-2 gap-2">
                    <button type="button" class="py-2 px-3 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-semibold text-[var(--text-secondary)] hover:text-[var(--text-primary)] flex items-center justify-center gap-1.5" onclick="openDocModal('<?= htmlspecialchars($moduleKey); ?>', 'usage', 'راهنمای استفاده از <?= htmlspecialchars(addslashes($mod['title'])); ?>')">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                        <span>راهنمای کاربری</span>
                    </button>
                    <button type="button" class="py-2 px-3 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-semibold text-[var(--text-secondary)] hover:text-[var(--text-primary)] flex items-center justify-center gap-1.5" onclick="openDocModal('<?= htmlspecialchars($moduleKey); ?>', 'code', 'معماری کد <?= htmlspecialchars(addslashes($mod['title'])); ?>')">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path></svg>
                        <span>معماری و کد</span>
                    </button>
                </div>
            </div>

            <div class="pt-4 border-t border-[var(--border-subtle)] flex items-center justify-between">
                <div>
                    <?php if (!empty($settingsUrl)): ?>
                        <a href="<?= htmlspecialchars($settingsUrl); ?>" class="text-xs font-bold text-[var(--accent-vivid)] hover:underline flex items-center gap-1">
                            <span>پیکربندی ماژول</span>
                            <span>←</span>
                        </a>
                    <?php else: ?>
                        <span class="text-[11px] text-[var(--text-muted)]">بدون صفحه اختصاصی</span>
                    <?php endif; ?>
                </div>

                <?php if ($mod['status_available']): ?>
                <form method="POST" action="modules.php" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="toggle_module" value="1">
                    <input type="hidden" name="module_id" value="<?= htmlspecialchars($moduleKey); ?>">
                    <input type="hidden" name="enable" value="<?= $isEnabled ? '0' : '1'; ?>">

                    <?php if ($isEnabled): ?>
                        <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-red-500/10 text-red-500 hover:bg-red-500 hover:text-white text-xs font-bold transition-colors" onclick="return confirm('آیا از غیرفعال‌سازی ماژول <?= htmlspecialchars(addslashes($mod['title'])); ?> اطمینان دارید؟');">
                            غیرفعال‌سازی
                        </button>
                    <?php else: ?>
                        <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90 transition-opacity">
                            فعال‌سازی ماژول
                        </button>
                    <?php endif; ?>
                </form>
                <?php endif; ?>
            </div>

        </div>
    <?php endforeach; ?>
</div>

<!-- ============================================================= -->
<!-- مودال نمایش مستندات ماژول (Markdown Doc Reader)               -->
<!-- ============================================================= -->
<dialog class="modal-box" id="docModal" aria-labelledby="docModalTitle" style="max-width: min(850px, calc(100% - 2rem));">
        <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)] mb-4">
            <h3 id="docModalTitle" class="text-sm font-bold text-[var(--text-primary)]">مستندات ماژول</h3>
            <button type="button" onclick="closeDocModal()" class="w-7 h-7 rounded-lg border border-[var(--border-subtle)] flex items-center justify-center text-[var(--text-muted)] hover:text-[var(--text-primary)]" aria-label="بستن">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>

        <div id="docModalContent" class="overflow-y-auto max-h-[65vh] text-xs leading-relaxed text-[var(--text-primary)] space-y-3">
            <div class="py-12 text-center text-[var(--text-muted)]">
                در حال دریافت مستندات...
            </div>
        </div>

        <div class="flex items-center justify-between pt-4 border-t border-[var(--border-subtle)] mt-5">
            <button type="button" onclick="copyDocContent()" id="copyDocBtn" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-xs font-semibold text-[var(--text-secondary)]">
                کپی متن مستندات
            </button>
            <button type="button" class="px-4 py-2 rounded-xl bg-[var(--accent-primary)] text-white text-xs font-bold" onclick="closeDocModal()">
                بستن پنجره
            </button>
        </div>
</dialog>

<script>
    let rawDocMarkdown = '';
    let docRequest;
    document.getElementById('docModal').addEventListener('close', () => {
        docRequest?.abort();
        rawDocMarkdown = '';
    });

    function openDocModal(moduleId, docType, title) {
        const modalTitle = document.getElementById('docModalTitle');
        const contentBox = document.getElementById('docModalContent');
        
        modalTitle.textContent = title;
        contentBox.innerHTML = '<div class="py-12 text-center text-[var(--text-muted)]">در حال دریافت مستندات...</div>';
        openModal('docModal');
        docRequest?.abort();
        docRequest = new AbortController();

        fetch('modules.php?ajax_doc=1&mod=' + encodeURIComponent(moduleId) + '&type=' + encodeURIComponent(docType), { signal: docRequest.signal })
            .then(res => res.json())
            .then(data => {
                if (data.success && data.content) {
                    rawDocMarkdown = data.content;
                    contentBox.innerHTML = '<div class="space-y-3">' + renderSimpleMarkdown(data.content) + '</div>';
                } else {
                    contentBox.innerHTML = '<div class="p-3 rounded-xl bg-red-500/10 text-red-500 text-xs">' + (data.message || 'خطا در بارگذاری مستندات') + '</div>';
                }
            })
            .catch(err => {
                if (err.name === 'AbortError') return;
                contentBox.innerHTML = '<div class="p-3 rounded-xl bg-red-500/10 text-red-500 text-xs">خطای ارتباط با سرور: ' + err.message + '</div>';
            });
    }

    function closeDocModal() {
        closeModal('docModal');
        rawDocMarkdown = '';
    }

    function copyDocContent() {
        if (!rawDocMarkdown) return;
        navigator.clipboard.writeText(rawDocMarkdown).then(() => {
            const btn = document.getElementById('copyDocBtn');
            const original = btn.textContent;
            btn.textContent = 'کپی شد!';
            setTimeout(() => { btn.textContent = original; }, 2000);
        });
    }

    function renderSimpleMarkdown(md) {
        if (!md) return '';
        let escaped = md;

        const codeBlocks = [];
        escaped = escaped.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function(match, lang, code) {
            const id = '___CODE_BLOCK_' + codeBlocks.length + '___';
            const safeCode = code.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            codeBlocks.push('<pre class="p-3 rounded-xl bg-slate-900 text-slate-100 font-mono text-[11px] overflow-x-auto text-left my-2" dir="ltr"><code>' + safeCode + '</code></pre>');
            return id;
        });

        escaped = escaped.replace(/`([^`]+)`/g, function(match, code) {
            return '<code class="px-1.5 py-0.5 rounded bg-[var(--bg-surface)] text-[var(--accent-vivid)] font-mono text-[11px]">' + code.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</code>';
        });

        escaped = escaped.replace(/^### (.*$)/gim, '<h3 class="text-sm font-bold text-[var(--text-primary)] mt-3 mb-1">$1</h3>');
        escaped = escaped.replace(/^## (.*$)/gim, '<h2 class="text-base font-extrabold text-[var(--text-primary)] mt-4 mb-2 pb-1 border-b border-[var(--border-subtle)]">$1</h2>');
        escaped = escaped.replace(/^# (.*$)/gim, '<h2 class="text-lg font-black text-[var(--text-primary)] mt-4 mb-2 pb-1 border-b border-[var(--border-subtle)]">$1</h2>');
        escaped = escaped.replace(/\*\*(.*?)\*\*/g, '<b class="font-bold text-[var(--text-primary)]">$1</b>');
        escaped = escaped.replace(/^> (.*$)/gim, '<blockquote class="pr-3 border-r-2 border-[var(--accent-vivid)] text-[var(--text-muted)] my-2 italic">$1</blockquote>');
        escaped = escaped.replace(/^\s*[-*]\s+(.*$)/gim, '<li class="mr-4 list-disc">$1</li>');

        escaped = escaped.replace(/\n\n+/g, '</p><p class="text-xs text-[var(--text-secondary)] leading-relaxed">');
        escaped = '<p class="text-xs text-[var(--text-secondary)] leading-relaxed">' + escaped + '</p>';

        codeBlocks.forEach((block, idx) => {
            escaped = escaped.replace('___CODE_BLOCK_' + idx + '___', block);
        });

        return escaped;
    }
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
