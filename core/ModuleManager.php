<?php
/**
 * Venux Core - Module & Plugin Manager Engine
 * موتور مدیریت، بارگذاری، فعال‌سازی و مستندات ماژول‌های توسعه‌پذیر هسته ونوکس
 */

if (!defined('VENUX_CORE')) {
    define('VENUX_CORE', true);
}

class VenuxModuleManager
{
    private static ?PDO $pdo = null;
    private static array $modulesCache = [];

    /**
     * مقداردهی اولیه موتور ماژولار با اتصال PDO
     */
    public static function init(?PDO $pdo = null): void
    {
        if ($pdo) {
            self::$pdo = $pdo;
        } elseif (self::$pdo === null && function_exists('getDBConnection')) {
            self::$pdo = getDBConnection();
        }

    }

    /**
     * مسیر پایه پوشه ماژول‌ها
     */

    public static function getModulesDir(): string
    {
        return dirname(__DIR__) . '/modules';
    }

    /**
     * اسکن و واکشی تمامی ماژول‌های موجود در سیستم همراه با وضعیت فعال بودن
     *
     * @return array
     */
    public static function getAvailableModules(): array
    {
        self::init();
        $dir = self::getModulesDir();
        if (!is_dir($dir)) {
            return [];
        }

        // واکشی وضعیت‌های ذخیره‌شده از دیتابیس و فایل پشتیبان محلی
        $dbStatus = [];
        $statusFile = self::getStatusFilePath();
        if (file_exists($statusFile)) {
            $dbStatus = json_decode(file_get_contents($statusFile), true) ?: [];
        }

        if (self::$pdo) {
            try {
                $stmt = self::$pdo->query("SELECT module_key, is_enabled FROM `system_modules`");
                while ($row = $stmt->fetch()) {
                    $dbStatus[$row['module_key']] = (bool)$row['is_enabled'];
                }
            } catch (Throwable $e) {}
        }

        $modules = [];
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $modulePath = $dir . '/' . $item;
            $metaFile   = $modulePath . '/module.json';

            if (is_dir($modulePath) && file_exists($metaFile)) {
                $json = json_decode(file_get_contents($metaFile), true) ?: [];
                $key  = $json['key'] ?? $item;

                // اگر هنوز در دیتابیس ثبت نشده، به صورت پیش‌فرض فعال در نظر گرفته می‌شود
                $isEnabled = $dbStatus[$key] ?? (bool)($json['default_enabled'] ?? true);

                $modules[$key] = [
                    'key'             => $key,
                    'name'            => $json['name'] ?? $item,
                    'title'           => $json['title'] ?? $item,
                    'description'     => $json['description'] ?? '',
                    'version'         => $json['version'] ?? '1.0.0',
                    'author'          => $json['author'] ?? 'Venux Core Team',
                    'icon'            => $json['icon'] ?? 'module',
                    'category'        => $json['category'] ?? 'عمومی',
                    'is_enabled'      => $isEnabled,
                    'settings_url'    => $json['settings_url'] ?? null,
                    'menu'            => $json['menu'] ?? null,
                    'has_usage_doc'   => file_exists($modulePath . '/doc_usage.md'),
                    'has_code_doc'    => file_exists($modulePath . '/doc_code.md'),
                    'path'            => $modulePath
                ];
            }
        }

        self::$modulesCache = $modules;
        return $modules;
    }

    /**
     * مسیر فایل محلی وضعیت ماژول‌ها جهت پشتیبان دیتابیس
     */
    private static function getStatusFilePath(): string
    {
        return dirname(__DIR__) . '/config/modules_status.json';
    }

    /**
     * نرمال‌سازی شناسه ماژول بر اساس کلید، عنوان یا نام پوشه
     */
    public static function resolveModuleKey(string $keyOrName): string
    {
        $dir = self::getModulesDir();
        if (!is_dir($dir)) {
            return trim($keyOrName);
        }

        $clean = trim($keyOrName);
        $items = scandir($dir);
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $modulePath = $dir . '/' . $item;
            $metaFile   = $modulePath . '/module.json';

            if (is_dir($modulePath) && file_exists($metaFile)) {
                $json = json_decode(file_get_contents($metaFile), true) ?: [];
                $key  = $json['key'] ?? $item;
                $name = $json['name'] ?? $item;
                $title = $json['title'] ?? $item;

                if (strcasecmp($clean, $key) === 0 || 
                    strcasecmp($clean, $item) === 0 || 
                    strcasecmp($clean, $name) === 0 || 
                    strcasecmp($clean, $title) === 0) {
                    return $key;
                }
            }
        }

        return preg_replace('/[^a-zA-Z0-9_-]/', '', $clean);
    }

    /**
     * بررسی فعال بودن یک ماژول مشخص
     *
     * @param string $moduleKey
     * @return bool
     */
    public static function isModuleEnabled(string $moduleKey): bool
    {
        self::init();
        $moduleKey = self::resolveModuleKey($moduleKey);

        if (empty(self::$modulesCache)) {
            self::getAvailableModules();
        }

        if (isset(self::$modulesCache[$moduleKey])) {
            return (bool)self::$modulesCache[$moduleKey]['is_enabled'];
        }

        // ۱. بررسی مستقیم دیتابیس
        if (self::$pdo) {
            try {
                $stmt = self::$pdo->prepare("SELECT is_enabled FROM `system_modules` WHERE module_key = ? LIMIT 1");
                $stmt->execute([$moduleKey]);
                $val = $stmt->fetchColumn();
                if ($val !== false) {
                    return (bool)$val;
                }
            } catch (Throwable $e) {}
        }

        // ۲. بررسی فایل پشتیبان وضعیت
        $statusFile = self::getStatusFilePath();
        if (file_exists($statusFile)) {
            $statusMap = json_decode(file_get_contents($statusFile), true) ?: [];
            if (isset($statusMap[$moduleKey])) {
                return (bool)$statusMap[$moduleKey];
            }
        }

        // ۳. بررسی مقدار پیش‌فرض فایل ماژول
        $metaFile = self::getModulesDir() . '/' . $moduleKey . '/module.json';
        if (file_exists($metaFile)) {
            $json = json_decode(file_get_contents($metaFile), true) ?: [];
            return (bool)($json['default_enabled'] ?? true);
        }

        return false;
    }

    /**
     * تغییر قطعی وضعیت فعال/غیرفعال بودن ماژول
     *
     * @param string $moduleKey
     * @param bool $enabled
     * @return bool
     */
    public static function setModuleStatus(string $moduleKey, bool $enabled): bool
    {
        self::init();
        $moduleKey = self::resolveModuleKey($moduleKey);

        if (self::$pdo === null || !is_file(self::getModulesDir() . '/' . $moduleKey . '/module.json')) {
            return false;
        }
        try {
            $stmt = self::$pdo->prepare("
                INSERT INTO system_modules (module_key, is_enabled, updated_at)
                VALUES (?, ?, NOW())
                ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), updated_at = NOW()
            ");
            $saved = $stmt->execute([$moduleKey, (int)$enabled]);
            if ($saved) {
                self::$modulesCache = [];
            }
            return $saved;
        } catch (Throwable $e) {
            error_log('Failed to toggle module status: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * دریافت مستندات ماژول
     */

    public static function getModuleDoc(string $moduleKey, string $docType = 'usage'): ?string
    {
        $moduleKey = self::resolveModuleKey($moduleKey);
        if (empty($moduleKey)) {
            return null;
        }
        $fileName = ($docType === 'code') ? 'doc_code.md' : 'doc_usage.md';
        $fullPath = self::getModulesDir() . '/' . $moduleKey . '/' . $fileName;
        $filePath = realpath($fullPath);
        $modulesRealDir = realpath(self::getModulesDir());

        if ($filePath && $modulesRealDir && str_starts_with($filePath, $modulesRealDir) && file_exists($filePath)) {
            return file_get_contents($filePath);
        }

        return null;
    }

    /**
     * دریافت اطلاعات یک ماژول خاص
     *
     * @param string $moduleKey
     * @return array|null
     */
    public static function getModule(string $moduleKey): ?array
    {
        $all = self::getAvailableModules();
        return $all[$moduleKey] ?? null;
    }

    /**
     * واکشی منوهای فعال سایدبار که توسط ماژول‌های فعال ثبت شده‌اند
     *
     * @return array
     */
    public static function getActiveSidebarMenus(): array
    {
        $all = self::getAvailableModules();
        $menus = [];

        foreach ($all as $mod) {
            if ($mod['is_enabled'] && !empty($mod['menu'])) {
                $m = $mod['menu'];
                // بررسی پرمیشن در صورت تعریف شدن
                $perm = $m['permission'] ?? null;
                if ($perm && function_exists('hasAdminPermission') && !hasAdminPermission($perm)) {
                    continue;
                }

                $menus[] = [
                    'module_key' => $mod['key'],
                    'title'      => $m['title'] ?? $mod['title'],
                    'url'        => $m['url'] ?? $mod['settings_url'],
                    'icon'       => $m['icon'] ?? $mod['icon'],
                    'active_key' => $m['active_key'] ?? basename($m['url'] ?? '')
                ];
            }
        }

        return $menus;
    }

    /**
     * اجرای هوک‌های سیستمی بین ماژول‌ها (Event Hook Trigger)
     *
     * @param string $hookName نام رویداد (مانند: on_payment_success, on_user_registered)
     * @param array $payload اطلاعات پارامتر رویداد
     * @return array نتایج برگشتی هوک‌ها
     */
    public static function triggerHook(string $hookName, array $payload = []): array
    {
        $modules = self::getAvailableModules();
        $results = [];

        foreach ($modules as $modKey => $mod) {
            if (!$mod['is_enabled']) continue;

            $hookFile = $mod['path'] . '/hooks.php';
            if (file_exists($hookFile)) {
                try {
                    $hookHandler = require $hookFile;
                    if (is_callable($hookHandler)) {
                        $results[$modKey] = $hookHandler($hookName, $payload, self::$pdo);
                    }
                } catch (Throwable $e) {
                    error_log("Module hook error in [{$modKey}]: " . $e->getMessage());
                }
            }
        }

        return $results;
    }
}
