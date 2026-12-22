CREATE TABLE IF NOT EXISTS sso_sms_clients (
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    FOREIGN KEY (client_id) REFERENCES sso_services(client_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sso_sms_login (
    request_id CHAR(48) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    destination CHAR(11) NOT NULL,
    otp_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    UNIQUE KEY (user_id,client_id),
    INDEX (expires_at),
    FOREIGN KEY (client_id) REFERENCES sso_sms_clients(client_id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
