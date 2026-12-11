-- ==============================================================================
-- Venux Core Architecture v2.0 - پایگاه داده کامل هسته مرکزی ونوکس
-- دامنه اختصاصی: core.venuxserver.com
-- ==============================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------------------------
-- 1. جدول مدیران و دسترسی‌های تفکیک‌شده (RBAC & Granular Permissions)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admins` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(50) NOT NULL UNIQUE COMMENT 'نام کاربری جهت ورود',
  `email` VARCHAR(191) NOT NULL UNIQUE COMMENT 'ایمیل رسمی مدیر',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'رمز عبور هش‌شده با الگوریتم bcrypt',
  `display_name` VARCHAR(100) NOT NULL COMMENT 'نام نمایشی مدیر در پنل',
  `role` VARCHAR(50) NOT NULL DEFAULT 'super_admin' COMMENT 'سطح یا عنوان نقش',
  `permissions` TEXT NULL COMMENT 'لیست JSON پرمیشن‌های تفکیک‌شده',
  `status` ENUM('active', 'suspended') NOT NULL DEFAULT 'active' COMMENT 'وضعیت حساب',
  `last_login_at` TIMESTAMP NULL DEFAULT NULL,
  `last_login_ip` VARCHAR(45) NULL DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 2. جدول کاربران یکپارچه (User Hub) با قابلیت هندل ده‌ها هزار کاربر
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `uuid` CHAR(36) NOT NULL UNIQUE,
  `username` VARCHAR(50) NOT NULL UNIQUE,
  `phone` VARCHAR(20) NULL UNIQUE,
  `phone_verified_at` TIMESTAMP NULL DEFAULT NULL,
  `email` VARCHAR(191) NULL UNIQUE,
  `email_verified_at` TIMESTAMP NULL DEFAULT NULL,
  `national_id` VARCHAR(10) NULL UNIQUE COMMENT 'کدملی برای کاربران وریفای‌شده',
  `address` TEXT NULL COMMENT 'آدرس پستی احراز هویت شده',
  `password_hash` VARCHAR(255) NOT NULL,
  `display_name` VARCHAR(100) NOT NULL,
  `status` ENUM('active', 'suspended', 'banned') NOT NULL DEFAULT 'active',
  `is_verified` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0: ثبت‌نام عادی, 1: وریفای کامل',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_users_username` (`username`),
  INDEX `idx_users_phone` (`phone`),
  INDEX `idx_users_email` (`email`),
  INDEX `idx_users_national_id` (`national_id`),
  INDEX `idx_users_status` (`status`),
  INDEX `idx_users_verified` (`is_verified`),
  INDEX `idx_users_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 3. جدول کیف پول‌های متمرکز (Unified Wallets)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wallets` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL UNIQUE,
  `balance_irr` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'موجودی بر حسب ریال',
  `locked_balance_irr` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_wallets_user_id` (`user_id`),
  CONSTRAINT `fk_wallets_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 4. دفترکل تراکنش‌های مالی غیرقابل بازگشت (Immutable Ledger)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wallet_transactions` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `wallet_id` BIGINT UNSIGNED NOT NULL,
  `amount` BIGINT NOT NULL COMMENT 'مثبت: شارژ / منفی: خرید',
  `balance_after` BIGINT UNSIGNED NOT NULL,
  `type` VARCHAR(32) NOT NULL DEFAULT 'service_purchase' COMMENT 'gateway_deposit, service_purchase, etc.',
  `service_source` VARCHAR(64) NOT NULL DEFAULT 'core' COMMENT 'سرویس یا پذیرنده ایجادکننده تراکنش',
  `reference_id` VARCHAR(100) NULL,
  `authority_code` VARCHAR(100) NULL,
  `description` TEXT NULL,
  `created_by_admin_id` BIGINT UNSIGNED NULL COMMENT 'شناسه ادمین انجام‌دهنده در تنظیمات دستی',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_wallet_tx_wallet_id` (`wallet_id`),
  INDEX `idx_wallet_tx_type` (`type`),
  INDEX `idx_wallet_tx_created_at` (`created_at`),
  CONSTRAINT `fk_wallet_tx_wallet` FOREIGN KEY (`wallet_id`) REFERENCES `wallets`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 5. جدول لاگ‌های امنیتی و اطلاعات استخراج‌شده دستگاه کاربر (Activity Logs)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_activity_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `action` VARCHAR(50) NOT NULL COMMENT 'register, login, token_issued, etc.',
  `ip_address` VARCHAR(45) NOT NULL,
  `user_agent` TEXT NULL,
  `os` VARCHAR(50) NULL,
  `browser` VARCHAR(50) NULL,
  `device_type` VARCHAR(30) NULL,
  `status` ENUM('success', 'failed') NOT NULL DEFAULT 'success',
  `details` TEXT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_user_logs_user_id` (`user_id`),
  INDEX `idx_user_logs_action` (`action`),
  INDEX `idx_user_logs_created_at` (`created_at`),
  CONSTRAINT `fk_user_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 6. جدول توکن‌های دسترسی متمرکز (Venux Core Tokens)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_tokens` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token` VARCHAR(128) NOT NULL UNIQUE,
  `token_type` VARCHAR(20) NOT NULL DEFAULT 'bearer',
  `expires_at` TIMESTAMP NOT NULL,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  `created_ip` VARCHAR(45) NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_user_tokens_token` (`token`),
  INDEX `idx_user_tokens_user_id` (`user_id`),
  CONSTRAINT `fk_user_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 7. جدول تنظیمات سیستمی و درگاه پرداخت (System Settings)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `system_settings` (
  `setting_key` VARCHAR(64) NOT NULL PRIMARY KEY,
  `setting_value` TEXT NULL,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `system_settings` (`setting_key`, `setting_value`) VALUES
('zarinpal_merchant_id', ''),
('zarinpal_sandbox', '1'),
('company_name', 'اکوسیستم یکپارچه ونوکس'),
('kavenegar_api_key', ''),
('kavenegar_sender', ''),
('kavenegar_status', '1'),
('kavenegar_otp_template', 'verify'),
('sms_notify_payment', '1')
ON DUPLICATE KEY UPDATE `setting_key` = VALUES(`setting_key`);

-- ------------------------------------------------------------------------------
-- 8. جدول فاکتورهای ۱۰ دقیقه‌ای و پرداخت زرین‌پال (Invoices)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `invoices` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `invoice_num` VARCHAR(64) NOT NULL UNIQUE,
  `user_id` BIGINT UNSIGNED NULL,
  `client_id` VARCHAR(64) NOT NULL DEFAULT 'testcore',
  `client_order_id` VARCHAR(64) NULL,
  `amount_irr` BIGINT UNSIGNED NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `callback_url` TEXT NOT NULL,
  `authority` VARCHAR(64) NULL,
  `status` ENUM('pending', 'paid', 'expired', 'failed', 'canceled') NOT NULL DEFAULT 'pending',
  `payment_ref_id` VARCHAR(64) NULL,
  `card_pan` VARCHAR(32) NULL,
  `expires_at` DATETIME NOT NULL,
  `paid_at` DATETIME NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_invoices_num` (`invoice_num`),
  INDEX `idx_invoices_authority` (`authority`),
  INDEX `idx_invoices_expires` (`expires_at`),
  INDEX `idx_invoices_status` (`status`),
  INDEX `idx_invoices_user` (`user_id`),
  CONSTRAINT `fk_invoices_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 9. جدول لاگ‌ها و تاریخچه پیامک‌های کاوه‌نگار (SMS Logs)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sms_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NULL,
  `receptor` VARCHAR(20) NOT NULL,
  `sender` VARCHAR(50) NULL,
  `message` TEXT NOT NULL,
  `type` VARCHAR(30) NOT NULL DEFAULT 'simple' COMMENT 'simple, lookup, system_alert',
  `template` VARCHAR(100) NULL,
  `token` VARCHAR(100) NULL,
  `kavenegar_message_id` VARCHAR(50) NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'queued' COMMENT 'sent, failed, queued, delivered',
  `cost` INT NULL,
  `error_message` TEXT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sms_receptor` (`receptor`),
  INDEX `idx_sms_user_id` (`user_id`),
  INDEX `idx_sms_type` (`type`),
  INDEX `idx_sms_status` (`status`),
  INDEX `idx_sms_created_at` (`created_at`),
  CONSTRAINT `fk_sms_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 10. جدول ماژول‌ها و اکوسیستم پلاگین‌ها (Venux Core Module Engine)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `system_modules` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `module_key` VARCHAR(64) NOT NULL UNIQUE COMMENT 'شناسه یکتای ماژول',
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1: فعال / 0: غیرفعال',
  `settings_json` TEXT NULL COMMENT 'پیکربندی اختصاصی ماژول',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_module_key` (`module_key`),
  INDEX `idx_module_enabled` (`is_enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `system_modules` (`module_key`, `is_enabled`)
VALUES
('payment_zarinpal', 1),
('sms_kavenegar', 1),
('auth_ui', 1),
('password_reset', 1)
ON DUPLICATE KEY UPDATE `module_key` = VALUES(`module_key`);

-- ------------------------------------------------------------------------------
-- 11. جدول ماژول بازیابی رمز عبور (Password Reset OTP Requests)
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `password_reset_requests` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `channel` ENUM('sms', 'email') NOT NULL,
  `destination` VARCHAR(191) NOT NULL,
  `otp_code` VARCHAR(10) NOT NULL,
  `reset_token` VARCHAR(64) NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('pending', 'verified', 'used', 'expired') NOT NULL DEFAULT 'pending',
  `ip_address` VARCHAR(45) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_pwd_user` (`user_id`),
  INDEX `idx_pwd_token` (`reset_token`),
  INDEX `idx_pwd_status` (`status`),
  INDEX `idx_pwd_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
