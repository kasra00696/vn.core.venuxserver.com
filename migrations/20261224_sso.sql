CREATE TABLE IF NOT EXISTS sso_services (
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    label VARCHAR(100) NOT NULL,
    callbacks TEXT NOT NULL,
    key_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 1,
    email_login TINYINT NOT NULL DEFAULT 0,
    require_mfa TINYINT NOT NULL DEFAULT 0,
    handoff TINYINT NOT NULL DEFAULT 0,
    scopes VARCHAR(120) NOT NULL,
    lifetime_days SMALLINT UNSIGNED NOT NULL,
    notifications VARCHAR(200) NOT NULL DEFAULT 'session.revoked_all',
    webhook VARCHAR(1024) NOT NULL DEFAULT '',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sso_access (
    token_id BIGINT UNSIGNED PRIMARY KEY,
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    scopes VARCHAR(120) NOT NULL,
    INDEX (client_id),
    FOREIGN KEY (token_id) REFERENCES user_tokens(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id CHAR(24) NOT NULL,
    client_id VARCHAR(64) NOT NULL,
    user_id BIGINT UNSIGNED NULL,
    event VARCHAR(48) NOT NULL,
    outcome VARCHAR(32) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(request_id), INDEX(client_id,created_at), INDEX(created_at), INDEX(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sso_deliveries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    client_id VARCHAR(64) NOT NULL,
    subject CHAR(36) NOT NULL,
    event VARCHAR(48) NOT NULL,
    attempts SMALLINT UNSIGNED DEFAULT 0,
    due_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(sent_at,due_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_oidc (
    code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    nonce VARCHAR(256) NOT NULL,
    scope VARCHAR(64) NOT NULL,
    FOREIGN KEY (code_hash) REFERENCES sso_codes(code_hash) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_email_login (
    request_id CHAR(48) CHARACTER SET ascii PRIMARY KEY,
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    destination VARCHAR(191) NOT NULL,
    otp_hash CHAR(64) NOT NULL,
    link_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX(expires_at),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_recovery_codes (
    user_id BIGINT UNSIGNED NOT NULL,
    digest CHAR(64) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (user_id,digest),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_passkeys (
    credential_hash CHAR(64) CHARACTER SET ascii PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    public_key TEXT NOT NULL,
    counter BIGINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
