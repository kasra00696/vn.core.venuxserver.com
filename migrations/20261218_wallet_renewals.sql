CREATE TABLE IF NOT EXISTS core_wallet_renewals (
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    service_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    max_amount_irr BIGINT UNSIGNED NOT NULL,
    first_due_date DATE NOT NULL,
    last_due_date DATE NULL,
    enabled TINYINT(1) NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (client_id, service_id, user_id),
    CONSTRAINT fk_wallet_renewal_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
