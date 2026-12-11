CREATE TABLE IF NOT EXISTS `user_browser_sessions` (
  `session_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `os` VARCHAR(64) NOT NULL,
  `browser` VARCHAR(64) NOT NULL,
  `device_type` VARCHAR(32) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `last_used_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  INDEX `idx_browser_sessions_user` (`user_id`, `expires_at`),
  INDEX `idx_browser_sessions_expiry` (`expires_at`),
  CONSTRAINT `fk_browser_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
