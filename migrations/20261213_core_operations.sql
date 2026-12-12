CREATE TABLE IF NOT EXISTS core_auth_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    started_at DATETIME NOT NULL,
    requests INT UNSIGNED NOT NULL,
    INDEX (started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_second_factors (
    admin_id BIGINT UNSIGNED PRIMARY KEY,
    secret VARBINARY(32) NOT NULL,
    last_step BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS invoice_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id BIGINT UNSIGNED NOT NULL,
    event VARCHAR(32) NOT NULL,
    detail VARCHAR(191) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (invoice_id, id),
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS invoice_notification_jobs (
    invoice_id BIGINT UNSIGNED PRIMARY KEY,
    provider_local_id BIGINT UNSIGNED NOT NULL UNIQUE,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    INDEX (completed_at, next_attempt_at),
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS control_sms_requests (
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (created_at)
) ENGINE=InnoDB;

UPDATE user_tokens SET token = CONCAT('sha256:', SHA2(token, 256))
WHERE CHAR_LENGTH(token) = 64 AND token REGEXP '^[0-9a-fA-F]+$';

CREATE TABLE IF NOT EXISTS core_recovery_challenges (
    public_id BIGINT UNSIGNED PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX (expires_at),
    FOREIGN KEY (request_id) REFERENCES password_reset_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_delivery_checks (
    log_id BIGINT UNSIGNED PRIMARY KEY,
    checked_at DATETIME NOT NULL,
    FOREIGN KEY (log_id) REFERENCES sms_logs(id) ON DELETE CASCADE
) ENGINE=InnoDB;
