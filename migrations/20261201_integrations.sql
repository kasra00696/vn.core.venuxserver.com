CREATE TABLE IF NOT EXISTS `system_modules` (
  `module_key` VARCHAR(64) NOT NULL PRIMARY KEY,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `settings_json` TEXT NULL,
  `installed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `invoice_integrations` (
  `invoice_id` BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  `payment_kind` ENUM('order', 'wallet_topup') NOT NULL,
  `merchant_id` VARCHAR(64) NOT NULL,
  `sandbox` TINYINT(1) NOT NULL,
  `request_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  `request_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  CONSTRAINT `fk_invoice_integrations_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sso_codes` (
  `code_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `client_id` VARCHAR(64) NOT NULL,
  `redirect_uri` TEXT NOT NULL,
  `expires_at` DATETIME NOT NULL,
  INDEX `idx_sso_codes_expiry` (`expires_at`),
  CONSTRAINT `fk_sso_codes_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_sms_limits` (
  `client_id` VARCHAR(64) NOT NULL PRIMARY KEY,
  `window_started_at` DATETIME NOT NULL,
  `requests` INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_sms_logs` (
  `sms_log_id` BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  `client_id` VARCHAR(64) NOT NULL,
  CONSTRAINT `fk_integration_sms_log` FOREIGN KEY (`sms_log_id`) REFERENCES `sms_logs`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
