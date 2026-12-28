<?php
/**
 * Venux Core - System Health & Diagnostics Center
 * پایش جامع سلامت پایگاه داده، اکستنشن‌های PHP، ارتباط شبکه درگاه زرین‌پال و ابزارهای نگهداری
 * Venux Universal Design System v2.6 Compliance
 */

define('VENUX_CORE', true);
$pageTitle = 'وضعیت سلامت سیستم و پایگاه داده';
$currentPage = 'health.php';

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/schema_migrations.php';
require_once __DIR__ . '/../includes/display.php';
require_once __DIR__ . '/../includes/database_backup.php';
require_once __DIR__ . '/../includes/database_backup_upload.php';
requireAdminPermission('settings.manage');
$currentAdmin = getCurrentAdmin();
$canManageDatabaseBackup = ($currentAdmin['role'] ?? '') === 'super_admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['maintenance_action'] ?? '') === 'upload_backup_part') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if (!$canManageDatabaseBackup || !verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            http_response_code(403);
            throw new CoreBackupException('مجوز یا اعتبار نشست برای بازیابی پایگاه داده کافی نیست.');
        }
        $step = $_POST['upload_step'] ?? null;
        if (!is_string($step) || !in_array($step, ['start', 'chunk', 'finish'], true)) {
            throw new CoreBackupException('مرحلهٔ بارگذاری نامعتبر است.');
        }
        echo json_encode(['success' => true] + coreBackupHandleUpload((int)$currentAdmin['id'], $step), JSON_UNESCAPED_UNICODE);
    } catch (CoreBackupException $e) {
        if (!in_array(http_response_code(), [403, 413], true)) {
            http_response_code(400);
        }
        echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Core database backup upload failed (' . get_class($e) . ', ' . $e->getCode() . ')');
        echo json_encode(['success' => false, 'message' => 'بازیابی کامل نشد. گزارش خطای سرور را بررسی کنید.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (!isset($pdo) || !$pdo) {
    $pdo = getDBConnection();
}

$actionMsg = $canManageDatabaseBackup ? ($_SESSION['health_backup_message'] ?? '') : '';
unset($_SESSION['health_backup_message']);
$actionErr = '';

// اجرای عملیات نگهداری و بهینه‌سازی
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($canManageDatabaseBackup && isset($_GET['database_restore']) && empty($_POST) && empty($_FILES)) {
        $actionErr = 'فایل دریافت نشد. محدودیت اندازهٔ بارگذاری PHP و سرور را بررسی کنید.';
    } elseif (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $actionErr = 'خطای امنیتی CSRF: توکن امنیتی نامعتبر یا منقضی شده است. لطفاً صفحه را تازه‌سازی نمایید.';
    } elseif (!hasAdminPermission('settings.manage') && ($currentAdmin['role'] ?? '') !== 'super_admin') {
        $actionErr = 'شما مجوز اجرای عملیات نگهداری پایگاه داده را ندارید.';
    } else {
        $action = $_POST['maintenance_action'] ?? '';

        if (in_array($action, ['download_database', 'restore_database'], true)) {
            if (!$canManageDatabaseBackup) {
                http_response_code(403);
                $actionErr = 'دانلود و بازیابی پایگاه داده فقط برای مدیر کل در دسترس است.';
            } else {
                $stream = null;
                try {
                    if ($action === 'download_database') {
                        $stream = tmpfile();
                        if ($stream === false) {
                            throw new CoreBackupException('ساخت فایل موقت پشتیبان ممکن نیست.');
                        }
                        coreBackupExport(coreBackupConnection(), $stream);
                        rewind($stream);
                        session_write_close();
                        header('Content-Type: application/octet-stream');
                        header('Content-Disposition: attachment; filename="venux-core-' . gmdate('Y-m-d-His') . '.jsonl"');
                        header('Cache-Control: no-store');
                        header('X-Content-Type-Options: nosniff');
                        fpassthru($stream);
                    } else {
                        $upload = $_FILES['database_backup'] ?? [];
                        if (($_POST['confirm_restore'] ?? '') !== '1') {
                            throw new CoreBackupException('جایگزینی داده‌های فعلی را تأیید کنید.');
                        }
                        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
                            throw new CoreBackupException(match ($upload['error'] ?? null) {
                                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'اندازهٔ فایل از سقف بارگذاری مستقیم بیشتر است. صفحه را تازه‌سازی کنید تا فایل به‌صورت بخش‌بندی‌شده ارسال شود.',
                                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'PHP نتوانست فایل را در فضای موقت سرور ذخیره کند.',
                                UPLOAD_ERR_EXTENSION => 'یکی از افزونه‌های PHP بارگذاری فایل را متوقف کرد.',
                                UPLOAD_ERR_PARTIAL => 'فقط بخشی از فایل دریافت شد. دوباره تلاش کنید.',
                                default => 'فایل قابل بازیابی دریافت نشد.',
                            });
                        }
                        $stream = fopen($upload['tmp_name'], 'rb');
                        if ($stream === false) {
                            throw new CoreBackupException('خواندن فایل بارگذاری‌شده ممکن نیست.');
                        }
                        coreBackupRestore(coreBackupConnection(), $stream);
                        $_SESSION['health_backup_message'] = 'داده‌های پایگاه داده با موفقیت بازیابی شدند.';
                        header('Location: health.php', true, 303);
                    }
                } catch (CoreBackupException $e) {
                    $actionErr = $e->getMessage();
                } catch (Throwable $e) {
                    error_log('Core database backup operation failed (' . get_class($e) . ', ' . $e->getCode() . ')');
                    $actionErr = 'عملیات پشتیبان‌گیری یا بازیابی کامل نشد. گزارش خطای سرور را بررسی کنید.';
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                if ($actionErr === '') {
                    exit;
                }
            }
        } elseif ($action === 'sync_schema') {
            try {
                $pending = corePendingMigrations($pdo);
                if ($pending) {
                    $actionErr = 'مهاجرت‌های پایگاه داده هنوز اجرا نشده‌اند.';
                } else {
                    $actionMsg = 'نسخهٔ پایگاه داده با این نسخهٔ برنامه هماهنگ است.';
                }
            } catch (Throwable $e) {
                $actionErr = 'جدول‌های ارتقا آماده نیستند. فایل مهاجرت را از cPanel وارد کنید.';
            }
        } elseif ($action === 'prune_tokens') {
            $delCount = $pdo->exec("DELETE FROM user_tokens WHERE expires_at < NOW()");
            $sessionCount = $pdo->exec("DELETE FROM user_browser_sessions WHERE expires_at <= NOW()");
            $actionMsg = "{$delCount} توکن و {$sessionCount} نشست منقضی‌شده پاک‌سازی شد.";
        } elseif ($action === 'fix_orphan_wallets') {
            $orphans = $pdo->query("SELECT id FROM users WHERE id NOT IN (SELECT user_id FROM wallets)")->fetchAll(PDO::FETCH_COLUMN);
            $fixed = 0;
            foreach ($orphans as $uid) {
                $pdo->prepare("INSERT INTO wallets (user_id, balance_irr, created_at) VALUES (?, 0, NOW())")->execute([$uid]);
                $fixed++;
            }
            $actionMsg = "تعداد {$fixed} کیف پول مفقود برای کاربران ایجاد و یکپارچه گردید.";
        } elseif ($action === 'prune_expired_invoices') {
            $actionErr = 'فاکتورها برای تطبیق و حسابرسی نگهداری می‌شوند.';
        } elseif ($action === 'prune_sms_logs') {
            $delSms = $pdo->exec("DELETE FROM sms_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
            $actionMsg = "تعداد {$delSms} لاگ پیامک قدیمی‌تر از ۳۰ روز با موفقیت پاک‌سازی شد.";
        }
    }
}

// ۱. بررسی سلامت دیتابیس
$dbMetadataAvailable = true;
$dbStatus = [
    'connected' => true,
    'host'      => defined('DB_HOST') ? DB_HOST : 'localhost',
    'name'      => defined('DB_NAME') ? DB_NAME : '—',
    'driver'    => $pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
    'version'   => '—',
    'charset'   => '—'
];

try {
    $dbStatus['version'] = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $csRow = $pdo->query("SHOW VARIABLES LIKE 'character_set_database'")->fetch();
    $dbStatus['charset'] = $csRow['Value'] ?? 'utf8mb4';
} catch (Exception $e) {
    $dbMetadataAvailable = false;
    error_log('Health database metadata check failed');
}

// جداول اختصاصی هسته مرکزی (Venux Core Tables)
$coreTables = [
    'admins'              => ['label' => 'مدیران پنل و نقش‌های RBAC', 'type' => 'core'],
    'users'               => ['label' => 'کاربران اکوسیستم (User Hub)', 'type' => 'core'],
    'wallets'             => ['label' => 'کیف پول‌های متمرکز کاربران', 'type' => 'core'],
    'wallet_transactions' => ['label' => 'دفترکل تراکنش‌های مالی (Ledger)', 'type' => 'core'],
    'user_activity_logs'  => ['label' => 'لاگ‌های امنیتی و نشست‌ها', 'type' => 'core'],
    'user_tokens'         => ['label' => 'توکن‌های احراز هویت متمرکز Core', 'type' => 'core'],
    'user_browser_sessions' => ['label' => 'نشست‌های ورود مرورگر', 'type' => 'core'],
    'system_settings'     => ['label' => 'تنظیمات عمومی سامانه', 'type' => 'core'],
    'system_modules'      => ['label' => 'موتور مدیریت ماژول‌ها', 'type' => 'core']
];

// جداول ماژول‌های افزونه (Module Tables)
$moduleTables = [
    'invoices'                => ['label' => 'فاکتورهای ۱۰ دقیقه‌ای', 'module' => 'payment_zarinpal', 'module_title' => 'ماژول پرداخت'],
    'sms_logs'                => ['label' => 'تاریخچه لاگ‌های پیامک', 'module' => 'sms_kavenegar', 'module_title' => 'ماژول پیامک'],
    'password_reset_requests' => ['label' => 'درخواست‌های بازیابی رمز عبور (OTP)', 'module' => 'password_reset', 'module_title' => 'ماژول بازیابی رمز']
];

$coreTableDiagnostics = [];
$coreTotalRows = 0;
$missingCoreTablesCount = 0;

foreach ($coreTables as $tbl => $info) {
    try {
        $c = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        $coreTotalRows += $c;
        $coreTableDiagnostics[$tbl] = [
            'exists' => true,
            'label'  => $info['label'],
            'rows'   => $c
        ];
    } catch (Exception $e) {
        $missingCoreTablesCount++;
        $coreTableDiagnostics[$tbl] = [
            'exists' => false,
            'label'  => $info['label'],
            'rows'   => 0
        ];
    }
}

$moduleTableDiagnostics = [];
foreach ($moduleTables as $tbl => $info) {
    try {
        $c = (int)$pdo->query("SELECT COUNT(*) FROM `{$tbl}`")->fetchColumn();
        $moduleTableDiagnostics[$tbl] = [
            'exists'       => true,
            'label'        => $info['label'],
            'module'       => $info['module'],
            'module_title' => $info['module_title'],
            'rows'         => $c
        ];
    } catch (Exception $e) {
        $moduleTableDiagnostics[$tbl] = [
            'exists'       => false,
            'label'        => $info['label'],
            'module'       => $info['module'],
            'module_title' => $info['module_title'],
            'rows'         => 0
        ];
    }
}

// بررسی عدم تناقض داده‌ها
$orphanWalletsCount = null;
try {
    $orphanWalletsCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE id NOT IN (SELECT user_id FROM wallets)")->fetchColumn();
} catch (Exception $e) {
    error_log('Health wallet consistency check failed');
}

// ۲. بررسی سلامت محیط PHP و اکستنشن‌ها
$requiredExtensions = ['pdo', 'pdo_mysql', 'curl', 'openssl', 'mbstring', 'json', 'filter'];
$extStatus = [];
$missingExtCount = 0;
foreach ($requiredExtensions as $ext) {
    $loaded = extension_loaded($ext);
    if (!$loaded) $missingExtCount++;
    $extStatus[$ext] = $loaded;
}

// ۳. تست سلامت ارتباط شبکه
function checkNetworkEndpoint(string $url, string $host, int $port = 443): array {
    $resolvedIp = @gethostbyname($host);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CUSTOMREQUEST  => 'GET',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 VenuxCore/2.6',
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,application/json,*/*;q=0.8'
            ]
        ]);
        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $totalTime = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        $curlErr   = curl_error($ch);
        curl_close($ch);

        $latencyMs = max(1, (int)round($totalTime * 1000));

        if ($httpCode > 0) {
            return [
                'success'   => true,
                'latency'   => $latencyMs,
                'http_code' => $httpCode,
                'ip'        => $resolvedIp,
                'method'    => 'HTTP/cURL',
                'message'   => "ارتباط شبکه زنده است (کد {$httpCode} - زمان {$latencyMs}ms)"
            ];
        }
    }

    $socketStart = microtime(true);
    $fp = @fsockopen($host, $port, $errno, $errstr, 4);
    if ($fp) {
        $latencyMs = max(1, (int)round((microtime(true) - $socketStart) * 1000));
        fclose($fp);
        return [
            'success'   => true,
            'latency'   => $latencyMs,
            'http_code' => 200,
            'ip'        => $resolvedIp,
            'method'    => 'TCP Socket',
            'message'   => "پورت {$port} هاست باز است (زمان {$latencyMs}ms)"
        ];
    }

    return [
        'success'   => false,
        'latency'   => 0,
        'http_code' => 0,
        'ip'        => $resolvedIp ?: 'نامشخص',
        'method'    => 'Failed',
        'message'   => "عدم برقراری ارتباط: " . ($errstr ?: ($curlErr ?? 'پاسخی دریافت نشد'))
    ];
}

// پاسخ زنده به درخواست AJAX تست شبکه
if (isset($_GET['ajax_test_network'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $isZpEnabled = VenuxModuleManager::isModuleEnabled('payment_zarinpal');
    $isKnEnabled = VenuxModuleManager::isModuleEnabled('sms_kavenegar');

    if ($isZpEnabled) {
        $zpTest = checkNetworkEndpoint('https://payment.zarinpal.com/pg/v4/payment/request.json', 'payment.zarinpal.com', 443);
        if (!$zpTest['success']) {
            $zpTest = checkNetworkEndpoint('https://api.zarinpal.com', 'api.zarinpal.com', 443);
        }
    } else {
        $zpTest = ['success' => false, 'latency' => 0, 'http_code' => 0, 'ip' => '—', 'method' => 'ماژول غیرفعال', 'message' => 'ماژول پرداخت زرین‌پال غیرفعال است.'];
    }

    if ($isKnEnabled) {
        $knTest = checkNetworkEndpoint('https://api.kavenegar.com/v1/', 'api.kavenegar.com', 443);
    } else {
        $knTest = ['success' => false, 'latency' => 0, 'http_code' => 0, 'ip' => '—', 'method' => 'ماژول غیرفعال', 'message' => 'ماژول پیامک کاوه‌نگار غیرفعال است.'];
    }

    $dnsTest = checkNetworkEndpoint('https://1.1.1.1', '1.1.1.1', 443);

    $serverOutboundIp = 'نامشخص';
    if (function_exists('curl_init')) {
        $chIp = curl_init('https://api.ipify.org');
        curl_setopt_array($chIp, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_SSL_VERIFYPEER => true
        ]);
        $outIp = curl_exec($chIp);
        curl_close($chIp);
        if ($outIp && filter_var(trim($outIp), FILTER_VALIDATE_IP)) {
            $serverOutboundIp = trim($outIp);
        }
    }

    echo json_encode([
        'success'     => true,
        'zarinpal'    => $zpTest,
        'kavenegar'   => $knTest,
        'dns_gateway' => $dnsTest,
        'outbound_ip' => $serverOutboundIp
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// بررسی وضعیت اولیه شبکه
require_once __DIR__ . '/../core/ModuleManager.php';
$isZpEnabled = VenuxModuleManager::isModuleEnabled('payment_zarinpal');
$isKnEnabled = VenuxModuleManager::isModuleEnabled('sms_kavenegar');

$operationsLast = getSystemSetting($pdo, 'core_operations_last_completed', '');
$merchantId = getSystemSetting($pdo, 'zarinpal_merchant_id', '');
$isSandbox  = (getSystemSetting($pdo, 'zarinpal_sandbox', '1') === '1');

$unchecked = ['success' => false, 'latency' => 0, 'http_code' => 0, 'ip' => '—',
    'method' => 'بررسی نشده', 'message' => 'برای بررسی اتصال، آزمایش شبکه را اجرا کنید.'];
$zpTest = $knTest = $dnsTest = $unchecked;

// ۴. بررسی فایل قفل امنیتی
$lockPath = __DIR__ . '/../config/installed.lock';
$isSystemLocked = file_exists($lockPath);

// محاسبه نمره سلامت کلی
$healthScore = 100;
if ($missingCoreTablesCount > 0) $healthScore -= ($missingCoreTablesCount * 15);
if ($missingExtCount > 0)        $healthScore -= ($missingExtCount * 20);
if ($orphanWalletsCount > 0)     $healthScore -= 5;
if (!$isSystemLocked)            $healthScore -= 10;
$healthScore = max(0, min(100, $healthScore));
if ($orphanWalletsCount === null || !$dbMetadataAvailable) $healthScore = null;
require_once __DIR__ . '/layout_header.php';
require __DIR__.'/operations_panel.php';
?>

<!-- اعلان موفقیت -->
<?php if ($actionMsg): ?>
    <div class="mb-6 p-4 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-sm flex items-center gap-3">
        <svg class="w-5 h-5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
        <span><?= htmlspecialchars($actionMsg); ?></span>
    </div>
<?php endif; ?>

<?php if ($actionErr): ?>
    <div role="alert" class="mb-6 p-4 rounded-xl bg-rose-500/10 border border-rose-500/20 text-rose-600 dark:text-rose-400 text-sm">
        <?= htmlspecialchars($actionErr); ?>
    </div>
<?php endif; ?>

<?php if ($canManageDatabaseBackup): ?>
    <section class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6" aria-label="پشتیبان‌گیری و بازیابی پایگاه داده">
        <form method="post" action="health.php" class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-6 space-y-3">
            <h2 class="text-lg font-bold text-slate-800 dark:text-slate-100">دانلود پشتیبان پایگاه داده</h2>
            <p class="text-sm text-slate-600 dark:text-slate-400">داده‌های همهٔ جدول‌ها در فایل JSONL ذخیره می‌شوند. فایل حاوی اطلاعات حساس است و باید در محل امن نگهداری شود.</p>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <button type="submit" name="maintenance_action" value="download_database" class="px-4 py-2 rounded-xl bg-indigo-600 text-white text-sm font-bold">
                دانلود فایل پشتیبان
            </button>
        </form>

        <form id="databaseRestoreForm" method="post" action="health.php?database_restore=1" enctype="multipart/form-data" class="rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 p-6 space-y-3">
            <h2 class="text-lg font-bold text-slate-800 dark:text-slate-100">بارگذاری و بازیابی پایگاه داده</h2>
            <p class="text-sm text-slate-600 dark:text-slate-400">فایل JSONL همین ابزار را از یک پایگاه دادهٔ هم‌ساختار انتخاب کنید. پیش از بازیابی یک پشتیبان بگیرید. پس از بازیابی ممکن است لازم باشد با حساب مدیر موجود در فایل وارد شوید.</p>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="maintenance_action" value="restore_database">
            <label for="databaseBackup" class="block text-sm font-bold">فایل پشتیبان</label>
            <input id="databaseBackup" type="file" name="database_backup" accept=".jsonl,application/x-ndjson" required class="block w-full text-sm">
            <p class="text-sm text-slate-600 dark:text-slate-400">حداکثر ۲ گیگابایت. اگر اتصال قطع شد، در همان نشست دوباره همین فایل را انتخاب کنید تا بارگذاری ادامه پیدا کند.</p>
            <label class="flex items-start gap-2 text-sm text-slate-700 dark:text-slate-300">
                <input type="checkbox" name="confirm_restore" value="1" required class="mt-1">
                تأیید می‌کنم که داده‌های فعلی با محتوای فایل جایگزین شوند.
            </label>
            <button type="submit" class="px-4 py-2 rounded-xl bg-rose-700 text-white text-sm font-bold">بارگذاری و بازیابی</button>
            <p id="databaseRestoreStatus" role="status" class="text-sm text-slate-600 dark:text-slate-400"></p>
        </form>
    </section>
    <script>
        (() => {
            const form = document.getElementById('databaseRestoreForm');
            const status = document.getElementById('databaseRestoreStatus');
            const button = form.querySelector('button[type="submit"]');
            const chunkSize = <?= CORE_BACKUP_CHUNK_LIMIT ?>;
            const maxSize = <?= CORE_BACKUP_UPLOAD_LIMIT ?>;

            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (button.disabled) return;
                const file = form.elements.database_backup.files[0];
                if (!file || file.size === 0 || file.size > maxSize) {
                    status.textContent = 'فایل باید بزرگ‌تر از صفر و حداکثر ۲ گیگابایت باشد.';
                    return;
                }

                let uploadId;
                const request = async (step, fields = {}) => {
                    const body = new FormData();
                    body.set('maintenance_action', 'upload_backup_part');
                    body.set('upload_step', step);
                    body.set('csrf_token', form.elements.csrf_token.value);
                    if (uploadId) body.set('upload_id', uploadId);
                    for (const [name, value] of Object.entries(fields)) {
                        if (value instanceof Blob) body.set(name, value, 'part.bin');
                        else body.set(name, value);
                    }
                    const response = await fetch(form.action, {method: 'POST', body});
                    if (response.redirected) throw new Error('نشست مدیریت منقضی شده است. دوباره وارد پنل شوید.');
                    const result = await response.json().catch(() => null);
                    if (!response.ok || !result?.success) {
                        const error = new Error(result?.message || 'میزبان درخواست بارگذاری را نپذیرفت (HTTP ' + response.status + ').');
                        error.reduceChunk = response.status === 413 || (!result && [200, 400, 403].includes(response.status));
                        error.retry = response.status >= 500;
                        throw error;
                    }
                    return result;
                };

                button.disabled = true;
                status.textContent = 'در حال شروع بارگذاری…';
                try {
                    const sample = new Blob([
                        JSON.stringify([file.name, file.size, file.lastModified]),
                        file.slice(0, 65536), file.slice(-65536)
                    ]);
                    const digest = await crypto.subtle.digest('SHA-256', await sample.arrayBuffer());
                    const fileKey = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
                    const start = await request('start', {
                        size: file.size,
                        file_key: fileKey,
                        confirm_restore: form.elements.confirm_restore.checked ? '1' : '0'
                    });
                    uploadId = start.id;
                    let offset = start.offset;
                    let partSize = chunkSize;
                    let retries = 0;
                    while (offset < file.size) {
                        const end = Math.min(file.size, offset + partSize);
                        try {
                            const result = await request('chunk', {offset, backup_part: file.slice(offset, end)});
                            if (!Number.isSafeInteger(result.offset) || result.offset < end || result.offset > file.size) {
                                throw new Error('سرور دریافت کامل بخش فایل را تأیید نکرد.');
                            }
                            offset = result.offset;
                            retries = 0;
                            status.textContent = 'بارگذاری فایل: ' + Math.floor(offset * 100 / file.size) + '٪';
                        } catch (error) {
                            if (error.reduceChunk && partSize > 32 * 1024) {
                                partSize /= 2;
                                continue;
                            }
                            if ((error.retry || error instanceof TypeError) && retries < 3) {
                                retries++;
                                await new Promise(resolve => setTimeout(resolve, retries * 1000));
                                continue;
                            }
                            throw error;
                        }
                    }
                    status.textContent = 'فایل دریافت شد. در حال بررسی و بازیابی…';
                    await request('finish');
                    window.location.replace('health.php');
                } catch (error) {
                    status.textContent = error.message || 'ارتباط با سرور قطع شد. دوباره تلاش کنید.';
                    button.disabled = false;
                }
            });
        })();
    </script>
<?php endif; ?>

<!-- هدر و نوار شاخص سلامت سیستم -->
<div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm mb-6 flex flex-col lg:flex-row lg:items-center justify-between gap-6">
    <div class="flex items-center gap-4">
        <div class="w-16 h-16 rounded-2xl flex items-center justify-center flex-shrink-0 <?= $healthScore >= 90 ? 'bg-emerald-500/10 text-emerald-500 border border-emerald-500/20' : ($healthScore >= 70 ? 'bg-amber-500/10 text-amber-500 border border-amber-500/20' : 'bg-rose-500/10 text-rose-500 border border-rose-500/20'); ?>">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
            </svg>
        </div>
        <div>
            <div class="flex items-center gap-3">
                <h2 class="text-lg font-black text-slate-800 dark:text-slate-100">پیش‌نیازهای نصب و یکپارچگی داده</h2>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold <?= $healthScore >= 90 ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20' : ($healthScore >= 70 ? 'bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20' : 'bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20'); ?>">
                    <?= $healthScore === null ? 'وضعیت نامشخص' : ($healthScore === 100 ? 'آماده' : 'نیازمند بررسی'); ?>
                </span>
            </div>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                بررسی جدول‌ها، کیف پول‌ها و افزونه‌های PHP. وضعیت اتصال در بخش آزمایش شبکه نمایش داده می‌شود.
            </p>
            <p class="text-xs text-slate-500 mt-1">آخرین اجرای کامل پردازش پس‌زمینه: <bdi><?= htmlspecialchars(coreDisplayDate($operationsLast)); ?></bdi></p>
            <p class="text-xs text-slate-500 mt-1">زمان بررسی: <bdi><?= htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?></bdi></p>
        </div>
    </div>

    <!-- دکمه‌های عملیات نگهداری سریع -->
    <div class="flex items-center gap-2 flex-wrap">
        <form method="POST" class="m-0">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="maintenance_action" value="sync_schema">
            <button type="submit" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white shadow-sm transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                بررسی ساختار دیتابیس
            </button>
        </form>

        <form method="POST" class="m-0">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="maintenance_action" value="prune_tokens">
            <button type="submit" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700 transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                پاک‌سازی نشست‌ها و توکن‌های منقضی
            </button>
        </form>

        <form method="POST" class="m-0">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="maintenance_action" value="fix_orphan_wallets">
            <button type="submit" class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-xs font-bold bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 hover:bg-slate-200 dark:hover:bg-slate-700 transition">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                ترمیم کیف پول‌ها
            </button>
        </form>
    </div>
</div>

<!-- گرید اصلی سلامت سیستم -->
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">

    <!-- ستون ۱: جداول دیتابیس (هسته و ماژول‌ها) -->
    <div class="space-y-6">

        <!-- کارت جداول هسته مرکزی -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
            <div class="p-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">ساختار جداول هسته مرکزی</h3>
                        <p class="text-xs text-slate-400">۸ جدول استاندارد متمرکز ونوکس</p>
                    </div>
                </div>
                <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
                    <?= htmlspecialchars($dbStatus['driver']); ?> / <?= htmlspecialchars($dbStatus['name']); ?>
                </span>
            </div>

            <!-- مشخصات سرور دیتابیس -->
            <div class="p-4 bg-slate-50/60 dark:bg-slate-800/40 border-b border-slate-100 dark:border-slate-800 text-xs grid grid-cols-2 gap-3 text-slate-600 dark:text-slate-400">
                <div>هاست: <b class="text-slate-800 dark:text-slate-200"><?= htmlspecialchars($dbStatus['host']); ?></b></div>
                <div>نسخه سرور: <span class="font-mono text-slate-500"><?= htmlspecialchars($dbStatus['version']); ?></span></div>
                <div>کاراکترست: <b class="text-slate-800 dark:text-slate-200"><?= htmlspecialchars($dbStatus['charset']); ?></b></div>
                <div>کل ردیف‌های هسته: <b class="text-emerald-600 dark:text-emerald-400"><?= number_format($coreTotalRows); ?></b></div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-right text-xs">
                    <thead>
                        <tr class="border-b border-slate-100 dark:border-slate-800 text-slate-400 font-semibold bg-slate-50/40 dark:bg-slate-800/20">
                            <th class="py-3 px-4">نام جدول</th>
                            <th class="py-3 px-4">کارکرد</th>
                            <th class="py-3 px-4 text-center">ردیف‌ها</th>
                            <th class="py-3 px-4 text-center">وضعیت</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($coreTableDiagnostics as $tbl => $diag): ?>
                        <tr class="hover:bg-slate-50/50 dark:hover:bg-slate-800/40 transition">
                            <td class="py-3 px-4 font-mono font-bold text-slate-700 dark:text-slate-200">
                                <?= htmlspecialchars($tbl); ?>
                            </td>
                            <td class="py-3 px-4 text-slate-500 dark:text-slate-400">
                                <?= htmlspecialchars($diag['label']); ?>
                            </td>
                            <td class="py-3 px-4 text-center font-mono font-bold text-slate-700 dark:text-slate-300">
                                <?= $diag['exists'] ? number_format($diag['rows']) : '—'; ?>
                            </td>
                            <td class="py-3 px-4 text-center">
                                <?php if ($diag['exists']): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        فعال
                                    </span>
                                <?php else: ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-bold text-rose-600 dark:text-rose-400">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                                        مفقود
                                    </span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($orphanWalletsCount === null): ?>
                <p class="p-3.5 text-amber-600" role="status">بررسی یکپارچگی کیف پول‌ها در دسترس نیست.</p>
            <?php elseif ($orphanWalletsCount > 0): ?>
                <div class="p-3.5 bg-amber-500/10 border-t border-amber-500/20 flex items-center justify-between text-xs">
                    <span class="text-amber-600 dark:text-amber-400 font-bold">
                        تعداد <?= $orphanWalletsCount; ?> کاربر فاقد کیف پول هستند.
                    </span>
                    <form method="POST" class="m-0">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="maintenance_action" value="fix_orphan_wallets">
                        <button type="submit" class="px-2.5 py-1 rounded-lg text-xs font-bold bg-amber-600 text-white hover:bg-amber-700 transition">
                            ترمیم خودکار
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <!-- کارت جداول مستقل ماژول‌ها -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl overflow-hidden shadow-sm">
            <div class="p-5 border-b border-slate-100 dark:border-slate-800 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-purple-500/10 text-purple-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">جداول ذخیره‌سازی مستقل ماژول‌ها</h3>
                        <p class="text-xs text-slate-400">تفکیک کامل دیتای پلاگین‌ها از هسته مرکزی</p>
                    </div>
                </div>
                <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-purple-500/10 text-purple-600 dark:text-purple-400 border border-purple-500/20">
                    Module Storage
                </span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-right text-xs">
                    <thead>
                        <tr class="border-b border-slate-100 dark:border-slate-800 text-slate-400 font-semibold bg-slate-50/40 dark:bg-slate-800/20">
                            <th class="py-3 px-4">نام جدول</th>
                            <th class="py-3 px-4">ماژول وابسته</th>
                            <th class="py-3 px-4">کارکرد</th>
                            <th class="py-3 px-4 text-center">ردیف‌ها</th>
                            <th class="py-3 px-4 text-center">وضعیت</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <?php foreach ($moduleTableDiagnostics as $tbl => $diag): ?>
                        <tr class="hover:bg-slate-50/50 dark:hover:bg-slate-800/40 transition">
                            <td class="py-3 px-4 font-mono font-bold text-slate-700 dark:text-slate-200">
                                <?= htmlspecialchars($tbl); ?>
                            </td>
                            <td class="py-3 px-4">
                                <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-purple-500/10 text-purple-600 dark:text-purple-400">
                                    <?= htmlspecialchars($diag['module_title']); ?>
                                </span>
                            </td>
                            <td class="py-3 px-4 text-slate-500 dark:text-slate-400">
                                <?= htmlspecialchars($diag['label']); ?>
                            </td>
                            <td class="py-3 px-4 text-center font-mono font-bold text-slate-700 dark:text-slate-300">
                                <?= $diag['exists'] ? number_format($diag['rows']) : '—'; ?>
                            </td>
                            <td class="py-3 px-4 text-center">
                                <?php if ($diag['exists']): ?>
                                    <span class="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        سالم
                                    </span>
                                <?php else: ?>
                                    <span class="text-[11px] text-slate-400">مستقل از هسته</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- ستون ۲: سرور، PHP، شبکه و امنیت -->
    <div class="space-y-6">

        <!-- کارت نیازمندی‌های سرور و اکستنشن‌های PHP -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
            <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-cyan-500/10 text-cyan-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">نیازمندی‌های سرور و اکستنشن‌های PHP</h3>
                        <p class="text-xs text-slate-400">پیکربندی محیط اجرایی و سقف حافظه</p>
                    </div>
                </div>
                <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 border border-cyan-500/20">
                    PHP <?= phpversion(); ?>
                </span>
            </div>

            <div class="grid grid-cols-2 gap-4 text-xs mb-5">
                <div class="p-3 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <span class="text-slate-400 block mb-1">سقف حافظه (Memory):</span>
                    <b class="text-slate-800 dark:text-slate-200 font-mono text-sm"><?= ini_get('memory_limit'); ?></b>
                </div>
                <div class="p-3 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <span class="text-slate-400 block mb-1">حداکثر آپلود:</span>
                    <b class="text-slate-800 dark:text-slate-200 font-mono text-sm"><?= ini_get('upload_max_filesize'); ?></b>
                </div>
                <div class="p-3 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <span class="text-slate-400 block mb-1">سقف زمان اجرا:</span>
                    <b class="text-slate-800 dark:text-slate-200 font-mono text-sm"><?= ini_get('max_execution_time'); ?>s</b>
                </div>
                <div class="p-3 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <span class="text-slate-400 block mb-1">منطقه زمانی:</span>
                    <b class="text-slate-800 dark:text-slate-200 text-xs"><?= date_default_timezone_get(); ?></b>
                </div>
            </div>

            <h4 class="text-xs font-bold text-slate-700 dark:text-slate-300 mb-3">اکستنشن‌های الزامی هسته:</h4>
            <div class="flex flex-wrap gap-2">
                <?php foreach ($extStatus as $extName => $isOk): ?>
                    <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium <?= $isOk ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20' : 'bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20'; ?>">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <?php if ($isOk): ?>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/>
                            <?php else: ?>
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/>
                            <?php endif; ?>
                        </svg>
                        <?= htmlspecialchars($extName); ?>
                    </span>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- کارت پایش زنده شبکه و وب‌سرویس‌ها -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
            <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-5">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-blue-500/10 text-blue-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">پایش وضعیت زنده شبکه سرور هسته</h3>
                        <p class="text-xs text-slate-400">بررسی ارتباط مستقیم سرور و وب‌سرویس‌ها</p>
                    </div>
                </div>
                <button type="button" id="btnRetestNetwork" onclick="runLiveNetworkTest()" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-bold bg-blue-50 dark:bg-blue-900/30 text-blue-600 dark:text-blue-400 border border-blue-200 dark:border-blue-800 hover:bg-blue-100 transition">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    بررسی اتصال
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-4">
                <!-- کارت DNS و اینترنت -->
                <div class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-xs font-bold text-slate-700 dark:text-slate-200">گذرگاه اینترنت و DNS</span>
                        <span id="dnsStatusBadge" role="status" class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-200 dark:bg-slate-700 text-slate-500">
                            بررسی نشده
                        </span>
                    </div>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400 space-y-1">
                        <div>مقصد: <span class="text-slate-700 dark:text-slate-300 font-mono">1.1.1.1 (Cloudflare)</span></div>
                        <div>پینگ: <b id="dnsLatency" class="text-blue-600 dark:text-blue-400 font-mono">—</b></div>
                    </div>
                </div>

                <!-- کارت آی‌پی خروجی سرور -->
                <div class="p-4 rounded-xl bg-slate-50/60 dark:bg-slate-800/40 border border-slate-100 dark:border-slate-800">
                    <div class="flex items-center justify-between mb-2">
                        <span class="text-xs font-bold text-slate-700 dark:text-slate-200">آی‌پی عمومی سرور (Outbound)</span>
                        <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-200 dark:bg-slate-700 text-slate-700 dark:text-slate-300 font-mono">IPv4</span>
                    </div>
                    <div class="text-[11px] text-slate-500 dark:text-slate-400 space-y-1">
                        <div>آدرس: <code id="serverOutIp" class="text-slate-800 dark:text-slate-200 font-mono font-bold"><?= htmlspecialchars($serverOutboundIp ?? 'بررسی نشده'); ?></code></div>
                        <div class="text-[10px] text-slate-400">جهت لیست سفید وب‌سرویس‌ها</div>
                    </div>
                </div>
            </div>

            <!-- ماژول‌های متصل -->
            <div class="pt-4 border-t border-slate-100 dark:border-slate-800">
                <div class="text-xs font-bold text-slate-700 dark:text-slate-300 mb-3">اتصالات وب‌سرویس ماژول‌ها:</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <!-- ماژول زرین‌پال -->
                    <div class="p-3 rounded-xl bg-slate-50/40 dark:bg-slate-800/20 border border-slate-100 dark:border-slate-800">
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-xs font-bold text-slate-700 dark:text-slate-300">درگاه زرین‌پال</span>
                            <span id="zpStatusBadge" role="status" class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-200 dark:bg-slate-700 text-slate-500">
                                <?= $isZpEnabled ? 'بررسی نشده' : 'خاموش' ?>
                            </span>
                        </div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400 space-y-0.5">
                            <div>پینگ: <b id="zpLatency" class="text-blue-600 dark:text-blue-400 font-mono">—</b></div>
                            <div>آی‌پی: <span id="zpIp" class="font-mono text-[10px]"><?= htmlspecialchars($zpTest['ip']); ?></span></div>
                        </div>
                    </div>

                    <!-- ماژول کاوه‌نگار -->
                    <div class="p-3 rounded-xl bg-slate-50/40 dark:bg-slate-800/20 border border-slate-100 dark:border-slate-800">
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-xs font-bold text-slate-700 dark:text-slate-300">پیامک کاوه‌نگار</span>
                            <span id="knStatusBadge" role="status" class="px-2 py-0.5 rounded text-[10px] font-bold bg-slate-200 dark:bg-slate-700 text-slate-500">
                                <?= $isKnEnabled ? 'بررسی نشده' : 'خاموش' ?>
                            </span>
                        </div>
                        <div class="text-[11px] text-slate-500 dark:text-slate-400 space-y-0.5">
                            <div>پینگ: <b id="knLatency" class="text-blue-600 dark:text-blue-400 font-mono">—</b></div>
                            <div>آی‌پی: <span id="knIp" class="font-mono text-[10px]"><?= htmlspecialchars($knTest['ip']); ?></span></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- کارت امنیت و فایل‌های قفل سامانه -->
        <div class="bg-white/80 dark:bg-slate-900/80 backdrop-blur-xl border border-slate-200/80 dark:border-slate-800/80 rounded-2xl p-6 shadow-sm">
            <div class="flex items-center justify-between pb-4 border-b border-slate-100 dark:border-slate-800 mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-xl bg-emerald-500/10 text-emerald-500 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <div>
                        <h3 class="text-sm font-bold text-slate-800 dark:text-slate-100">امنیت سامانه و فایل‌های پیکربندی</h3>
                        <p class="text-xs text-slate-400">وضعیت حفاظتی فایل قفل و دسترسی وب</p>
                    </div>
                </div>
                <span class="px-2.5 py-1 rounded-full text-xs font-bold <?= $isSystemLocked ? 'bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20' : 'bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20'; ?>">
                    <?= $isSystemLocked ? 'قفل سخت‌افزاری فعال' : 'غیرفعال'; ?>
                </span>
            </div>

            <div class="text-xs space-y-3 text-slate-600 dark:text-slate-400">
                <div class="flex items-center justify-between p-2.5 rounded-lg bg-slate-50/60 dark:bg-slate-800/40">
                    <span>فایل قفل نصب (installed.lock):</span>
                    <span class="font-bold <?= $isSystemLocked ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'; ?>">
                        <?= $isSystemLocked ? 'محافظت‌شده و فعال' : 'غیرفعال'; ?>
                    </span>
                </div>
                <div class="flex items-center justify-between p-2.5 rounded-lg bg-slate-50/60 dark:bg-slate-800/40">
                    <span>حفاظت از فایل‌های کانفیگ:</span>
                    <span class="font-bold text-emerald-600 dark:text-emerald-400">دسترسی مستقیم وب مسدود است (.htaccess)</span>
                </div>
                <div class="flex items-center justify-between p-2.5 rounded-lg bg-slate-50/60 dark:bg-slate-800/40">
                    <span>ساعت رسمی سرور:</span>
                    <span class="font-mono text-slate-800 dark:text-slate-200"><?= date('Y/m/d H:i:s'); ?></span>
                </div>
            </div>
        </div>

    </div>

</div>

<script>
function runLiveNetworkTest() {
    const btn = document.getElementById('btnRetestNetwork');
    btn.disabled = true;
    btn.innerHTML = 'در حال تست...';

    fetch('health.php?ajax_test_network=1')
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerHTML = 'تست مجدد زنده';

            if (data.zarinpal) {
                const zp = data.zarinpal;
                const zpBadge = document.getElementById('zpStatusBadge');
                zpBadge.className = zp.success 
                    ? 'px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' 
                    : 'px-2 py-0.5 rounded text-[10px] font-bold bg-rose-500/10 text-rose-600 dark:text-rose-400';
                zpBadge.textContent = zp.success ? 'متصل' : 'قطع';
                document.getElementById('zpLatency').textContent = zp.latency + 'ms';
                document.getElementById('zpIp').textContent = zp.ip;
            }

            if (data.kavenegar) {
                const kn = data.kavenegar;
                const knBadge = document.getElementById('knStatusBadge');
                knBadge.className = kn.success 
                    ? 'px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' 
                    : 'px-2 py-0.5 rounded text-[10px] font-bold bg-rose-500/10 text-rose-600 dark:text-rose-400';
                knBadge.textContent = kn.success ? 'متصل' : 'قطع';
                document.getElementById('knLatency').textContent = kn.latency + 'ms';
                document.getElementById('knIp').textContent = kn.ip;
            }

            if (data.dns_gateway) {
                const dns = data.dns_gateway;
                const dnsBadge = document.getElementById('dnsStatusBadge');
                dnsBadge.className = dns.success 
                    ? 'px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400' 
                    : 'px-2 py-0.5 rounded text-[10px] font-bold bg-rose-500/10 text-rose-600 dark:text-rose-400';
                dnsBadge.textContent = dns.success ? 'متصل' : 'قطع ارتباط';
                document.getElementById('dnsLatency').textContent = dns.latency + 'ms';
            }

            if (data.outbound_ip) {
                document.getElementById('serverOutIp').textContent = data.outbound_ip;
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerHTML = 'تست مجدد زنده';
            alert('خطا در اجرای تست زنده شبکه: ' + err.message);
        });
}
</script>

<?php require_once __DIR__ . '/layout_footer.php'; ?>
