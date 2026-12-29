<?php
/**
 * Venux Core v2.6 - Kavenegar SMS Management Hub
 * مدیریت وب‌سرویس پیامک کاوه‌نگار، ارسال پیامک تکی و الگو (Lookup)، پایش مانده اعتبار و تاریخچه پیام‌ها
 * بدون ایموجی متنی، پالت دوگانه ونوکس، آیکون‌های وکتور خطی
 */

define('VENUX_CORE', true);
$pageTitle = 'وب‌سرویس پیامک کاوه‌نگار (SMS Hub)';
$currentPage = 'sms.php';

require_once __DIR__ . '/../includes/auth.php';
requireAdminPermission('sms.view');
require_once __DIR__ . '/data_status.php';
require_once __DIR__ . '/../core/ModuleManager.php';

$pdo ??= getDBConnection();

if (!VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
    require_once __DIR__ . '/layout_header.php';
    echo '<div class="flex items-center justify-between p-4 rounded-2xl border border-amber-500/30 bg-amber-500/10 text-amber-600 text-xs font-bold shadow-sm">
        <div>ماژول وب‌سرویس پیامک کاوه‌نگار (sms_kavenegar) در حال حاضر غیرفعال است. جهت فعال‌سازی، لطفاً این ماژول را در مدیریت ماژول‌ها روشن فرمایید.</div>
        <a href="modules.php" class="px-3 py-1.5 rounded-xl bg-amber-500 text-white font-bold hover:opacity-90">مدیریت ماژول‌ها ←</a>
    </div>';
    require __DIR__ . '/sms_account_requests.php';
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

require_once __DIR__ . '/../includes/kavenegar.php';

$canManageSms = hasAdminPermission('sms.send');
$flash = $_SESSION['control_sms_flash'] ?? [];
unset($_SESSION['control_sms_flash']);
$successMsg = $flash['success'] ?? '';
$errorMsg = $flash['error'] ?? '';
$testResult = $flash['test'] ?? null;
$requestKey = bin2hex(random_bytes(16));

// پردازش فرم‌های پیامک
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $successMsg = $errorMsg = '';
    $testResult = null;
    $deliveryLogId = filter_var($_POST['check_sms_delivery'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $errorMsg = 'خطای امنیتی CSRF: توکن امنیتی نامعتبر یا منقضی شده است. لطفاً صفحه را تازه‌سازی نمایید.';
    } elseif ($deliveryLogId !== false) {
        if (readControlData('sms-delivery', static fn () => refreshKavenegarDelivery($pdo, $deliveryLogId))) {
            $successMsg = 'وضعیت پیامک از کاوه‌نگار به‌روز شد.';
        } else {
            $errorMsg = 'وضعیت تازه‌ای از کاوه‌نگار ثبت نشد. اگر اخیراً استعلام کرده‌اید، یک دقیقه صبر کنید.';
        }
    } elseif (isset($_POST['save_settings']) && $canManageSms) {
        $apiKey      = trim($_POST['kavenegar_api_key'] ?? '');
        $sender      = trim($_POST['kavenegar_sender'] ?? '');
        $status      = ($_POST['kavenegar_status'] ?? '') === '1' ? '1' : '0';
        $otpTemplate = trim($_POST['kavenegar_otp_template'] ?? 'verify');
        $mobileTemplate = $_POST['kavenegar_mobile_verification_template'] ?? kavenegarMobileVerificationTemplate($pdo);
        $mobileTemplate = is_string($mobileTemplate) ? trim($mobileTemplate) : null;
        $notifyPay   = ($_POST['sms_notify_payment'] ?? '0') === '1' ? '1' : '0';

        $settings = [
            'kavenegar_sender' => $sender,
            'kavenegar_status' => $status,
            'kavenegar_otp_template' => $otpTemplate,
            'kavenegar_mobile_verification_template' => $mobileTemplate,
            'sms_notify_payment' => $notifyPay,
        ];
        if ($apiKey !== '') {
            $settings['kavenegar_api_key'] = $apiKey;
        }
        if ($mobileTemplate === null || !preg_match('/^[A-Za-z0-9-]{0,100}$/D', $mobileTemplate)) {
            $errorMsg = 'نام الگوی تأیید موبایل باید با حروف انگلیسی، عدد یا خط تیره و بدون فاصله وارد شود.';
        } elseif (saveSystemSettings($pdo, $settings)) {
            $successMsg = 'تنظیمات وب‌سرویس پیامک کاوه‌نگار ذخیره شد.';
        } else {
            $errorMsg = 'ذخیره تنظیمات وب‌سرویس پیامک انجام نشد.';
        }
    } elseif ($canManageSms && (isset($_POST['test_sms']) || isset($_POST['send_manual_sms']))) {
        $key = $_POST['sms_request_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            $errorMsg = 'فرم ارسال منقضی شده است. دوباره فرم را باز کنید.';
        } else {
            $admin = getCurrentAdmin();
            $kind = isset($_POST['test_sms']) ? 'test' : 'manual';
            $claim = $pdo->prepare('INSERT IGNORE INTO control_sms_requests (request_key) VALUES (?)');
            $claim->execute([hash('sha256', $admin['id'] . ':' . $kind . ':' . $key)]);
            if ($claim->rowCount() !== 1) {
                $errorMsg = 'این درخواست قبلاً ثبت شده است. وضعیت را در تاریخچه بررسی کنید.';
            }
        }
    }
    if ($errorMsg === '' && isset($_POST['test_sms']) && $canManageSms) {
        $testReceptor = is_string($_POST['test_receptor'] ?? null) ? trim($_POST['test_receptor']) : '';
        $testMode = $_POST['test_mode'] ?? '';
        $token = is_string($_POST['test_token'] ?? null) ? trim($_POST['test_token']) : '';

        if ($testReceptor === '') {
            $testResult = [
                'success' => false,
                'message' => 'لطفاً شماره موبایل دریافت‌کننده پیامک تست را وارد فرمایید.'
            ];
        } elseif ($testMode === 'mobile_verification') {
            $testResult = sendKavenegarMobileVerification($pdo, $testReceptor, $token);
        } elseif ($testMode === 'lookup') {
            $template = trim(getSystemSetting($pdo, 'kavenegar_otp_template', 'verify'));
            $testResult = $template === '' || $token === ''
                ? ['success' => false, 'message' => 'نام الگوی تأییدشده را در تنظیمات ذخیره کنید و مقدار توکن تست را وارد کنید.']
                : sendKavenegarLookup($pdo, $testReceptor, $template, $token);
        } elseif ($testMode === 'simple') {
            $testText = is_string($_POST['test_text'] ?? null)
                ? trim($_POST['test_text'])
                : 'تست ارتباط هسته ونوکس با وب‌سرویس پیامک کاوه‌نگار';
            $testResult = sendKavenegarSms($pdo, $testReceptor, $testText);
        } else {
            $testResult = ['success' => false, 'message' => 'روش ارسال پیامک تست را انتخاب کنید.'];
        }
    } elseif ($errorMsg === '' && isset($_POST['send_manual_sms']) && $canManageSms) {
        $targetMode = $_POST['send_mode'] ?? 'simple';
        $receptor = is_string($_POST['manual_receptor'] ?? null) ? trim($_POST['manual_receptor']) : '';
        $userIdVal = filter_var($_POST['manual_user_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $recipientChanged = false;
        if ($userIdVal !== null) {
            $uStmt = $pdo->prepare('SELECT phone FROM users WHERE id = ?');
            $uStmt->execute([$userIdVal]);
            $storedPhone = (string)$uStmt->fetchColumn();
            $recipientChanged = $storedPhone === '' || $storedPhone !== $receptor;
        }

        if ($recipientChanged) {
            $errorMsg = 'شمارهٔ کاربر تغییر کرده است. گیرنده را دوباره انتخاب کنید.';
        } elseif (empty($receptor)) {
            $errorMsg = 'شماره موبایل گیرنده پیامک وارد نشده است.';
        } elseif ($targetMode === 'lookup') {
            $tpl    = trim($_POST['lookup_template'] ?? '');
            $tok1   = trim($_POST['lookup_token1'] ?? '');
            $tok2   = trim($_POST['lookup_token2'] ?? '') ?: null;
            $tok3   = trim($_POST['lookup_token3'] ?? '') ?: null;

            if (empty($tpl) || empty($tok1)) {
                $errorMsg = 'برای ارسال با الگو، نام الگو و حداقل مقدار پارامتر اول (توکن) الزامی است.';
            } else {
                $sendRes = sendKavenegarLookup($pdo, $receptor, $tpl, $tok1, $tok2, $tok3, $userIdVal);
                if ($sendRes['success']) {
                    $successMsg = "پیامک الگو برای ارسال پذیرفته شد (شناسه پیامک: {$sendRes['message_id']}).";
                } else {
                    $errorMsg = $sendRes['message'];
                }
            }
        } else {
            $msgContent = trim($_POST['simple_message'] ?? '');
            $customLine = trim($_POST['custom_sender'] ?? '') ?: null;

            if (empty($msgContent)) {
                $errorMsg = 'متن پیامک نمی‌تواند خالی باشد.';
            } else {
                $sendRes = sendKavenegarSms($pdo, $receptor, $msgContent, $customLine, $userIdVal);
                if ($sendRes['success']) {
                    $successMsg = "پیامک متنی برای ارسال پذیرفته شد (شناسه پیامک: {$sendRes['message_id']}).";
                } else {
                    $errorMsg = $sendRes['message'];
                }
            }
        }
    }
    $_SESSION['control_sms_flash'] = ['success' => $successMsg, 'error' => $errorMsg, 'test' => $testResult];
    $pageTarget = $deliveryLogId === false ? 'sms.php' : 'sms.php?sms_log=' . $deliveryLogId . '#sms-ledger';
    header('Location: ' . $pageTarget, true, 303);
    exit;
}

require_once __DIR__ . '/layout_header.php';
$apiKey       = getSystemSetting($pdo, 'kavenegar_api_key', '');
$senderLine   = getSystemSetting($pdo, 'kavenegar_sender', '');
$isSmsEnabled = (getSystemSetting($pdo, 'kavenegar_status', '1') === '1');
$otpTemplate  = getSystemSetting($pdo, 'kavenegar_otp_template', 'verify');
$mobileTemplate = kavenegarMobileVerificationTemplate($pdo);
$notifyPay    = (getSystemSetting($pdo, 'sms_notify_payment', '1') === '1');

$accountInfo = null;
if (!empty($apiKey)) {
    $accountInfo = getKavenegarAccountInfo($apiKey);
}

// فیلترها و صفحه‌بندی
$filterStatus = is_string($_GET['status'] ?? null) ? trim($_GET['status']) : '';
$filterType   = is_string($_GET['type'] ?? null) ? trim($_GET['type']) : '';
$search       = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$smsLogId     = filter_var($_GET['sms_log'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$filterQuery  = http_build_query(['status' => $filterStatus, 'type' => $filterType, 'q' => $search]);
$page         = max(1, filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT) ?: 1);
$perPage      = 20;

$whereClauses = [];
$params = [];

if ($smsLogId !== false) {
    $whereClauses[] = "s.id = ?";
    $params[] = $smsLogId;
}

if ($filterStatus === 'failed') {
    $whereClauses[] = "s.status IN ('failed', 'undelivered')";
} elseif (!empty($filterStatus)) {
    $whereClauses[] = "s.status = ?";
    $params[] = $filterStatus;
}

if (!empty($filterType)) {
    $whereClauses[] = "s.type = ?";
    $params[] = $filterType;
}

if (!empty($search)) {
    $whereClauses[] = "(s.receptor LIKE ? OR s.message LIKE ? OR s.kavenegar_message_id LIKE ? OR u.username LIKE ?)";
    $like = "%{$search}%";
    $params = array_merge($params, [$like, $like, $like, $like]);
}

$whereSql = !empty($whereClauses) ? "WHERE " . implode(" AND ", $whereClauses) : "";

$totalRecords = readControlData('sms-count', static function () use ($pdo, $whereSql, $params) {
    $countStmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM sms_logs s 
        LEFT JOIN users u ON s.user_id = u.id 
        {$whereSql}
    ");
    $countStmt->execute($params);
    return (int)$countStmt->fetchColumn();
});

$totalPages = max(1, (int)ceil(($totalRecords ?? 0) / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$smsLogs = $totalRecords === null ? null : readControlData('sms-list', static function () use ($pdo, $whereSql, $params, $perPage, $offset) {
    $logQuery = "
        SELECT s.*, u.username, u.display_name 
        FROM sms_logs s 
        LEFT JOIN users u ON s.user_id = u.id 
        {$whereSql}
        ORDER BY s.id DESC 
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $stmt = $pdo->prepare($logQuery);
    $stmt->execute($params);
    return $stmt->fetchAll();
});
$listSource = $totalRecords === null ? 'sms-count' : 'sms-list';

$stats = readControlData('sms-stats', static function () use ($pdo) {
    $stats['total']     = (int)$pdo->query("SELECT COUNT(*) FROM sms_logs")->fetchColumn();
    $stats['sent']      = (int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE status IN ('sent', 'delivered')")->fetchColumn();
    $stats['failed']    = (int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE status IN ('failed', 'undelivered')")->fetchColumn();
    $stats['delivered'] = (int)$pdo->query("SELECT COUNT(*) FROM sms_logs WHERE status = 'delivered'")->fetchColumn();
    return $stats;
});

$targetUserId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
$prefillRecipient = null;
if ($canManageSms && $targetUserId > 0) {
    $lookup = $pdo->prepare("SELECT id, username, display_name, phone FROM users WHERE id = ? AND phone <> ''");
    $lookup->execute([$targetUserId]);
    $prefillRecipient = $lookup->fetch() ?: null;
}
?>

<!-- هدر ماژول پیامک -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-[var(--border-subtle)]">
    <div>
        <h2 class="text-xl sm:text-2xl font-black text-[var(--text-primary)]">مدیریت پیامک</h2>
        <p class="text-xs text-[var(--text-secondary)]">ارسال پیامک تکی، کدهای اعتبارسنجی OTP الگو و پایش وضعیت پیام‌ها</p>
    </div>
</div>

<?php if ($successMsg): ?>
    <div class="flex items-center gap-3 p-4 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 text-xs font-bold shadow-sm">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
        <span><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
<?php endif; ?>

<?php if ($errorMsg): ?>
    <div class="flex items-center gap-3 p-4 rounded-2xl border border-red-500/30 bg-red-500/10 text-red-600 text-xs font-bold shadow-sm">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
        <span><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8'); ?></span>
    </div>
<?php endif; ?>

<?php if ($testResult): ?>
    <div class="p-4 rounded-2xl border <?= $testResult['success'] ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-600' : 'border-red-500/30 bg-red-500/10 text-red-600'; ?> text-xs font-bold shadow-sm flex items-center gap-3">
        <div class="flex-1">
            <b><?= $testResult['success'] ? 'نتیجه ارسال موفقیت‌آمیز تست پیامک:' : 'خطا در ارسال پیامک تست:'; ?></b>
            <div class="mt-1 font-normal"><?= htmlspecialchars($testResult['message']); ?></div>
            <?php if (!empty($testResult['message_id'])): ?>
                <div class="mt-1 font-mono text-[11px] opacity-80">
                    شناسه پیگیری کاوه‌نگار: <?= htmlspecialchars($testResult['message_id']); ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<!-- کارت‌های شاخص پیامک -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5">
    
    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">مانده اعتبار پنل</span>
            <span class="w-8 h-8 rounded-xl bg-purple-500/10 text-purple-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <?php if ($accountInfo && $accountInfo['success']): ?>
                <span class="text-2xl font-black text-[var(--text-primary)] font-mono">
                    <?= number_format(ceil($accountInfo['remain_credit'] / 10)); ?>
                </span>
                <span class="text-xs text-[var(--text-muted)] block mt-0.5">تومان شارژ در کاوه‌نگار</span>
            <?php elseif (empty($apiKey)): ?>
                <span class="text-sm font-bold text-[var(--text-muted)]">تنظیم نشده</span>
                <span class="text-xs text-[var(--text-muted)] block mt-0.5">کلید API Key را وارد کنید</span>
            <?php else: ?>
                <span class="text-sm font-bold text-red-500">عدم اتصال</span>
                <span class="text-xs text-[var(--text-muted)] block mt-0.5">کلید API نامعتبر است</span>
            <?php endif; ?>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)] font-mono">
            Kavenegar REST API
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">وضعیت سرویس</span>
            <span class="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-xl font-black <?= $isSmsEnabled ? 'text-emerald-600' : 'text-red-500'; ?>">
                <?= $isSmsEnabled ? 'فعال و عملیاتی' : 'غیرفعال شده'; ?>
            </span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">وضعیت وب‌سرویس پیامک هسته</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            آماده ارسال الگو و پیام
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">پیامک‌های موفق</span>
            <span class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-emerald-600 font-mono"><?= controlMetric($stats['sent'] ?? null, 'sms-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">پیامک ارسال‌شده</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-emerald-600 font-bold">
            تحویل‌شده به مخابرات
        </div>
    </div>

    <div class="p-5 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm flex flex-col justify-between">
        <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-bold text-[var(--text-muted)]">پیامک‌های ناموفق</span>
            <span class="w-8 h-8 rounded-xl bg-red-500/10 text-red-500 flex items-center justify-center">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
            </span>
        </div>
        <div class="my-2">
            <span class="text-2xl font-black text-red-500 font-mono"><?= controlMetric($stats['failed'] ?? null, 'sms-stats'); ?></span>
            <span class="text-xs text-[var(--text-muted)] block mt-0.5">خطای تحویل یا بلک‌لیست</span>
        </div>
        <div class="pt-3 border-t border-[var(--border-subtle)] text-[11px] text-[var(--text-muted)]">
            ثبت‌شده در لاگ خطاها
        </div>
    </div>

</div>

<!-- تنظیمات و ابزارهای ارسال -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-6">

    <!-- فرم تنظیمات درگاه پیامک (Span 6) -->
    <div class="lg:col-span-6 p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
        <div class="pb-3 border-b border-[var(--border-subtle)]">
            <h3 class="text-sm font-bold text-[var(--text-primary)]">تنظیمات وب‌سرویس پیامک کاوه‌نگار</h3>
        </div>

        <form method="POST" class="space-y-3 text-xs">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="sms_request_key" value="<?= $requestKey ?>">
            <input type="hidden" name="save_settings" value="1">

            <div>
                <label class="block font-bold text-[var(--text-secondary)] mb-1">کلید دسترسی وب‌سرویس (API Key) *</label>
                <input 
                    type="password" 
                    aria-label="کلید کاوه‌نگار" name="kavenegar_api_key"
                    class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]" 
                    autocomplete="new-password"
                    placeholder="<?= $apiKey !== '' ? 'برای حفظ کلید فعلی خالی بگذارید' : 'کلید را از پنل کاوه‌نگار وارد کنید'; ?>"
                    dir="ltr"
                    <?= !$canManageSms ? 'disabled' : ''; ?>
                    <?= $apiKey === '' ? 'required' : ''; ?>
                >
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="kavenegar_sender" class="block font-bold text-[var(--text-secondary)] mb-1">خط فرستنده (اختیاری)</label>
                    <input 
                        type="text" 
                        id="kavenegar_sender"
                        aria-label="خط ارسال" name="kavenegar_sender"
                        class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]" 
                        value="<?= htmlspecialchars($senderLine); ?>" 
                        aria-describedby="kavenegar_sender_hint"
                        dir="ltr"
                        <?= !$canManageSms ? 'disabled' : ''; ?>
                    >
                    <p id="kavenegar_sender_hint" class="mt-1 text-[var(--text-secondary)]">برای پیامک متنی، خط مجاز حساب را وارد کنید یا از خط پیش‌فرض پنل استفاده کنید. در ارسال با الگو، کاوه‌نگار خط فرستنده را تعیین می‌کند.</p>
                </div>

                <div>
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">الگوی پیش‌فرض پیامک عمومی (Lookup)</label>
                    <input 
                        type="text" 
                        aria-label="الگوی پیش‌فرض پیامک عمومی" name="kavenegar_otp_template"
                        class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]" 
                        value="<?= htmlspecialchars($otpTemplate); ?>" 
                        placeholder="verify" 
                        dir="ltr"
                        <?= !$canManageSms ? 'disabled' : ''; ?>
                    >
                </div>
                <div>
                    <label for="mobileVerificationTemplate" class="block font-bold text-[var(--text-secondary)] mb-1">الگوی تأیید شماره موبایل</label>
                    <input type="text" id="mobileVerificationTemplate" name="kavenegar_mobile_verification_template"
                        class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]"
                        value="<?= htmlspecialchars($mobileTemplate); ?>" placeholder="<?= KAVENEGAR_DEFAULT_MOBILE_VERIFICATION_TEMPLATE; ?>"
                        maxlength="100" dir="ltr" aria-describedby="mobileVerificationTemplateHint"
                        <?= !$canManageSms ? 'disabled' : ''; ?>>
                    <p id="mobileVerificationTemplateHint" class="mt-1 text-[var(--text-secondary)]">برای ورود پیامکی، بازیابی رمز عبور، تأیید شماره حساب و درخواست send_otp بدون نام الگو استفاده می‌شود.</p>
                </div>
            </div>

            <div class="p-3.5 rounded-2xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] space-y-2">
                <label class="flex items-center gap-2 cursor-pointer font-bold text-[var(--text-primary)]">
                    <input type="checkbox" name="kavenegar_status" value="1" <?= $isSmsEnabled ? 'checked' : ''; ?> class="rounded" <?= !$canManageSms ? 'disabled' : ''; ?>>
                    <span>فعال بودن وب‌سرویس پیامک در اکوسیستم ونوکس</span>
                </label>

                <label class="flex items-center gap-2 cursor-pointer text-[var(--text-secondary)]">
                    <input type="checkbox" name="sms_notify_payment" value="1" <?= $notifyPay ? 'checked' : ''; ?> class="rounded" <?= !$canManageSms ? 'disabled' : ''; ?>>
                    <span>ارسال پیامک تایید پرداخت فاکتور به مشتری</span>
                </label>
            </div>

            <?php if ($canManageSms): ?>
                <button type="submit" class="w-full py-2.5 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90">
                    ذخیره پیکربندی پیامک ←
                </button>
            <?php endif; ?>
        </form>
    </div>

    <!-- ابزار تست زنده و ارسال پیامک دستی (Span 6) -->
    <div class="lg:col-span-6 space-y-6">

        <!-- تست فوری اتصال -->
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="pb-3 border-b border-[var(--border-subtle)]">
                <h3 class="text-sm font-bold text-[var(--text-primary)]">تست زنده اتصال به درگاه کاوه‌نگار</h3>
            </div>
            <form method="POST" class="space-y-3 text-xs">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="sms_request_key" value="<?= $requestKey ?>">
                <input type="hidden" name="test_sms" value="1">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-[var(--text-secondary)] mb-1">شماره موبایل تست</label>
                        <input type="text" aria-label="شماره آزمایش" name="test_receptor" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="09121234567" dir="ltr" required>
                    </div>
                    <div>
                        <label for="smsTestMode" class="block font-bold text-[var(--text-secondary)] mb-1">روش ارسال تست</label>
                        <select id="smsTestMode" name="test_mode" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]">
                            <option value="mobile_verification">الگوی تأیید شماره موبایل (<?= htmlspecialchars($mobileTemplate); ?>)</option>
                            <option value="lookup">الگوی پیش‌فرض پیامک عمومی (Lookup)</option>
                            <option value="simple">پیامک متنی</option>
                        </select>
                    </div>
                    <div id="smsTestText" class="hidden sm:col-span-2">
                        <label class="block font-bold text-[var(--text-secondary)] mb-1">متن تست</label>
                        <input type="text" aria-label="متن آزمایش" name="test_text" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] text-xs focus:outline-none focus:border-[var(--accent-vivid)]" value="تست اتصال موفقیت‌آمیز ونوکس به کاوه‌نگار">
                    </div>
                    <div id="smsTestLookup" class="sm:col-span-2">
                        <label for="smsTestToken" class="block font-bold text-[var(--text-secondary)] mb-1">توکن تست برای الگوی ذخیره‌شده</label>
                        <input type="text" id="smsTestToken" name="test_token" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]" dir="ltr" required>
                        <p class="mt-1 text-[var(--text-secondary)]">الگوی انتخابی باید در پنل کاوه‌نگار تأیید شده باشد. برای تأیید موبایل، کد ۶ رقمی وارد کنید.</p>
                    </div>
                </div>
                <button type="submit" class="w-full py-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-bold hover:border-[var(--accent-vivid)]" <?= (!$canManageSms || empty($apiKey)) ? 'disabled' : ''; ?>>
                    ارسال آنی پیامک تست ←
                </button>
            </form>
        </div>

        <!-- ارسال پیامک دستی -->
        <div class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
            <div class="pb-3 border-b border-[var(--border-subtle)]">
                <h3 class="text-sm font-bold text-[var(--text-primary)]">ارسال پیامک آزاد یا اعتبارسنجی (Lookup)</h3>
            </div>
            <form method="POST" class="space-y-3 text-xs" id="manualSmsForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="sms_request_key" value="<?= $requestKey ?>">
                <input type="hidden" name="send_manual_sms" value="1">
                <input type="hidden" name="manual_user_id" id="manualSmsUserId" value="<?= (int)($prefillRecipient['id'] ?? 0) ?: '' ?>">

                <div class="flex items-center gap-4">
                    <label class="flex items-center gap-1.5 cursor-pointer">
                        <input type="radio" name="send_mode" value="simple" checked onchange="toggleSendMode('simple')">
                        <span class="font-bold text-[var(--text-primary)]">پیامک متنی</span>
                    </label>
                    <label class="flex items-center gap-1.5 cursor-pointer">
                        <input type="radio" name="send_mode" value="lookup" onchange="toggleSendMode('lookup')">
                        <span class="font-bold text-[var(--text-primary)]">الگوی اعتبارسنجی (Lookup)</span>
                    </label>
                </div>

                <?php if ($canManageSms): ?>
                <div class="space-y-2">
                    <label for="smsUserSearch" class="block font-bold text-[var(--text-secondary)]">جست‌وجوی گیرنده با نام یا شماره</label>
                    <input type="search" id="smsUserSearch" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)]" autocomplete="off">
                    <div id="smsSearchResults" class="grid gap-1" role="group" aria-label="نتایج جست‌وجو"></div>
                    <p id="smsSearchStatus" role="status"><?= $prefillRecipient ? htmlspecialchars(($prefillRecipient['display_name'] ?: $prefillRecipient['username']) . ' — ' . $prefillRecipient['phone']) : '' ?></p>
                </div>
                <?php endif; ?>

                <div>
                    <label for="manualReceptor" class="block font-bold text-[var(--text-secondary)] mb-1">شماره موبایل گیرنده *</label>
                    <input type="text" aria-label="گیرنده پیام" name="manual_receptor" id="manualReceptor" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs focus:outline-none focus:border-[var(--accent-vivid)]" value="<?= htmlspecialchars($prefillRecipient['phone'] ?? ''); ?>" placeholder="09121234567" dir="ltr" required>
                </div>

                <div id="simpleSendFields">
                    <label class="block font-bold text-[var(--text-secondary)] mb-1">متن پیامک *</label>
                    <textarea aria-label="متن پیام" name="simple_message" rows="2" class="w-full p-2.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] text-xs focus:outline-none focus:border-[var(--accent-vivid)]" placeholder="متن پیامک خود را بنویسید..."></textarea>
                </div>

                <div id="lookupSendFields" class="hidden space-y-2">
                    <div>
                        <label class="block font-bold text-[var(--text-secondary)] mb-1">نام الگو (Template Name) *</label>
                        <input type="text" aria-label="قالب پیام" name="lookup_template" class="w-full p-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs" value="<?= htmlspecialchars($otpTemplate); ?>" dir="ltr">
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block font-bold text-[var(--text-secondary)] mb-1">پارامتر اول (%token) *</label>
                            <input type="text" aria-label="متغیر اول" name="lookup_token1" class="w-full p-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs" placeholder="مثلاً: 123456" dir="ltr">
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--text-secondary)] mb-1">پارامتر دوم (%token2)</label>
                            <input type="text" aria-label="متغیر دوم" name="lookup_token2" class="w-full p-2 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-primary)] font-mono text-xs" placeholder="مثلاً: ونوکس" dir="ltr">
                        </div>
                    </div>
                </div>

                <button type="submit" class="w-full py-2.5 rounded-xl bg-[var(--accent-vivid)] text-white text-xs font-bold hover:opacity-90" <?= (!$canManageSms || empty($apiKey)) ? 'disabled' : ''; ?>>
                    ارسال پیامک از طریق کاوه‌نگار ←
                </button>
            </form>
        </div>

    </div>

</div>

<?php require __DIR__ . '/sms_account_requests.php'; ?>

<!-- جدول لاگ‌های پیامک‌های ارسالی -->
<div id="sms-ledger" class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <div class="flex items-center justify-between pb-3 border-b border-[var(--border-subtle)]">
        <div class="flex items-center gap-2">
            <svg class="w-4 h-4 text-[var(--accent-vivid)]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path></svg>
            <h3 class="text-sm font-bold text-[var(--text-primary)]">دفترکل لاگ‌ها و پیامک‌های ارسالی</h3>
        </div>
        <span class="text-xs text-[var(--text-muted)] font-mono"><?php if ($smsLogs !== null): ?>تعداد <?= number_format($totalRecords) ?> &bull; صفحه <?= $page ?> از <?= $totalPages ?><?php endif; ?></span>
    </div>

    <div class="overflow-x-auto">
        <table class="responsive-admin-table w-full text-xs">
            <thead>
                <tr class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                    <th class="pb-3 font-semibold text-center">شناسه</th>
                    <th class="pb-3 font-semibold text-right">گیرنده / کاربر</th>
                    <th class="pb-3 font-semibold text-center">نوع پیامک</th>
                    <th class="pb-3 font-semibold text-right">متن ارسالی</th>
                    <th class="pb-3 font-semibold text-center">خط فرستنده</th>
                    <th class="pb-3 font-semibold text-center">وضعیت</th>
                    <th class="pb-3 font-semibold text-center">کد پیگیری</th>
                    <th class="pb-3 font-semibold text-center">زمان ثبت</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if ($smsLogs === null): ?>
                    <tr><td colspan="8" class="py-10 text-center" role="status"><?= htmlspecialchars(controlDataUnavailable($listSource)) ?></td></tr>
                <?php elseif (!$smsLogs): ?>
                    <tr>
                        <td colspan="8" class="py-10 text-center text-[var(--text-muted)]">
                            هیچ پیامکی ثبت نشده است.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($smsLogs as $log): ?>
                        <tr>
                            <td data-column="شناسه" data-detail class="py-3 text-center align-middle font-mono text-[var(--text-muted)]">#<?= $log['id']; ?></td>

                            <td data-column="گیرنده / کاربر" class="py-3 text-right align-middle">
                                <span class="font-bold font-mono text-[var(--text-primary)] block"><?= htmlspecialchars($log['receptor']); ?></span>
                                <?php if ($log['username']): ?>
                                    <span class="text-[10px] text-[var(--text-muted)] font-mono">@<?= htmlspecialchars($log['username']); ?></span>
                                <?php endif; ?>
                            </td>

                            <td data-column="نوع پیامک" data-detail class="py-3 text-center align-middle">
                                <?php if ($log['type'] === 'lookup'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-purple-500/10 text-purple-600 inline-flex items-center justify-center">الگو (Lookup)</span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-500/10 text-blue-600 inline-flex items-center justify-center">ساده متنی</span>
                                <?php endif; ?>
                            </td>

                            <td data-column="متن ارسالی" data-detail class="py-3 text-right align-middle max-w-xs text-xs text-[var(--text-secondary)]">
                                <div><?= htmlspecialchars($log['message']); ?></div>
                                <?php if (!empty($log['error_message'])): ?>
                                    <div class="text-red-500 text-[10px] mt-0.5"><?= htmlspecialchars($log['error_message']); ?></div>
                                <?php endif; ?>
                            </td>

                            <td data-column="خط فرستنده" data-detail class="py-3 text-center align-middle font-mono text-[11px] text-[var(--text-muted)]">
                                <?= htmlspecialchars($log['sender'] ?: '—'); ?>
                            </td>

                            <td data-column="وضعیت" class="py-3 text-center align-middle">
                                <?php if ($log['status'] === 'delivered'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/10 text-emerald-600 inline-flex items-center justify-center">تحویل‌شده</span>
                                <?php elseif ($log['status'] === 'sent'): ?>
                                    <span>پذیرفته‌شده، تحویل هنوز تأیید نشده</span>
                                <?php elseif ($log['status'] === 'undelivered'): ?>
                                    <span>تحویل نشد</span>
                                <?php elseif ($log['status'] === 'failed'): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-500 inline-flex items-center justify-center">ناموفق</span>
                                <?php else: ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/10 text-amber-600 inline-flex items-center justify-center"><?= htmlspecialchars($log['status']); ?></span>
                                <?php endif; ?>

                                <?php if ($log['kavenegar_message_id'] && in_array($log['status'], ['sent', 'queued'], true)): ?>
                                    <form method="post" class="mt-1">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                        <button class="text-[var(--accent-vivid)]" name="check_sms_delivery" value="<?= (int)$log['id'] ?>">استعلام تحویل</button>
                                    </form>
                                <?php endif; ?>
                                <button type="button" class="row-details-toggle" aria-expanded="false">نمایش جزئیات</button>
                            </td>

                            <td data-column="کد پیگیری" data-detail class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                <?= htmlspecialchars($log['kavenegar_message_id'] ?: '—'); ?>
                            </td>

                            <td data-column="زمان ثبت" data-detail class="py-3 text-center align-middle font-mono text-[10px] text-[var(--text-muted)]">
                                <?= date('Y/m/d H:i', strtotime($log['created_at'])); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- صفحه‌بندی -->
    <?php if ($smsLogs !== null && $totalPages > 1): ?>
        <div class="flex flex-col sm:flex-row items-center justify-between gap-3 pt-4 border-t border-[var(--border-subtle)] text-xs text-[var(--text-muted)]">
            <div>نمایش صفحه <?= $page; ?> از <?= $totalPages; ?> (کل لاگ‌ها: <?= number_format($totalRecords); ?>)</div>
            <div class="flex items-center gap-1.5">
                <?php if ($page > 1): ?>
                    <a href="?page=<?= $page - 1; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">قبلی</a>
                <?php endif; ?>

                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                    <a href="?page=<?= $p; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="w-8 h-8 rounded-xl flex items-center justify-center font-bold <?= $p === $page ? 'bg-[var(--accent-vivid)] text-white' : 'border border-[var(--border-subtle)] bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
                        <?= $p; ?>
                    </a>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="?page=<?= $page + 1; ?>&amp;<?= htmlspecialchars($filterQuery, ENT_QUOTES, 'UTF-8'); ?>" class="px-3 py-1.5 rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] hover:text-[var(--text-primary)]">بعدی</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
const smsTestMode = document.getElementById('smsTestMode');
function updateSmsTestFields() {
    const lookup = smsTestMode.value !== 'simple';
    document.getElementById('smsTestText').classList.toggle('hidden', lookup);
    document.getElementById('smsTestLookup').classList.toggle('hidden', !lookup);
    document.getElementById('smsTestToken').required = lookup;
}
smsTestMode.addEventListener('change', updateSmsTestFields);
updateSmsTestFields();

const smsSearch = document.getElementById('smsUserSearch');
if (smsSearch) {
    const results = document.getElementById('smsSearchResults');
    const status = document.getElementById('smsSearchStatus');
    const phone = document.getElementById('manualReceptor');
    const userId = document.getElementById('manualSmsUserId');
    let timer;
    let searchVersion = 0;
    let selected = status.textContent.trim();
    phone.addEventListener('input', () => {
        userId.value = '';
        selected = '';
        status.textContent = '';
    });
    smsSearch.addEventListener('input', () => {
        clearTimeout(timer);
        const version = ++searchVersion;
        const query = smsSearch.value.trim();
        results.replaceChildren();
        status.textContent = selected;
        if (!query) return;
        timer = setTimeout(async () => {
            try {
                const response = await fetch('api_users.php?scope=sms&q=' + encodeURIComponent(query));
                if (!response.ok) throw new Error('Search failed');
                const users = await response.json();
                if (version !== searchVersion) return;
                status.textContent = users.length ? selected : 'گیرنده‌ای پیدا نشد.';
                for (const user of users) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'p-2 text-start border border-[var(--border-subtle)] rounded-lg';
                    button.textContent = (user.display_name || user.username) + ' (@' + user.username + ') — ' + user.phone;
                    button.addEventListener('click', () => {
                        phone.value = user.phone;
                        userId.value = user.id;
                        selected = button.textContent;
                        status.textContent = selected;
                        smsSearch.value = '';
                        phone.focus();
                        results.replaceChildren();
                    });
                    results.append(button);
                }
            } catch {
                if (version === searchVersion) status.textContent = 'جست‌وجو موقتاً در دسترس نیست.';
            }
        }, 250);
    });
}

function toggleSendMode(mode) {
    document.getElementById('simpleSendFields').classList.toggle('hidden', mode === 'lookup');
    document.getElementById('lookupSendFields').classList.toggle('hidden', mode !== 'lookup');
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
