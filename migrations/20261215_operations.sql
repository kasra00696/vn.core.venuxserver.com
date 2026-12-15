CREATE TABLE IF NOT EXISTS core_payment_reviews (
    invoice_id BIGINT UNSIGNED PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    next_check DATETIME NOT NULL,
    outcome VARCHAR(32) NOT NULL,
    manual TINYINT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (manual,next_check),
    FOREIGN KEY (invoice_id) REFERENCES invoices(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS core_operation_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    release_id VARCHAR(64) NOT NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME,
    outcome VARCHAR(20) NOT NULL DEFAULT 'running',
    attempts INT NOT NULL DEFAULT 0,
    settled INT NOT NULL DEFAULT 0,
    errors INT NOT NULL DEFAULT 0,
    sms_errors INT NOT NULL DEFAULT 0,
    duration_ms INT UNSIGNED DEFAULT NULL,
    INDEX (started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS core_wallet_orders (
    client_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    order_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    wallet_id BIGINT UNSIGNED NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    state VARCHAR(16) NOT NULL,
    expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (client_id,order_id),
    INDEX (state,expires_at),
    FOREIGN KEY (wallet_id) REFERENCES wallets(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS core_user_factors (
    user_id BIGINT UNSIGNED PRIMARY KEY,
    secret VARBINARY(32) NOT NULL,
    last_step BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='invoices' AND index_name='idx_paid_time') =0, 'ALTER TABLE invoices ADD INDEX idx_paid_time (status,paid_at,created_at,amount_irr)', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;
SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='invoices' AND index_name='idx_review_time') =0, 'ALTER TABLE invoices ADD INDEX idx_review_time (status,expires_at,id)', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;
SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='invoices' AND index_name='idx_invoices_num') >0, 'ALTER TABLE invoices DROP INDEX idx_invoices_num', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;
SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='wallet_transactions' AND index_name='idx_wallet_authority') =0, 'ALTER TABLE wallet_transactions ADD INDEX idx_wallet_authority (wallet_id,authority_code)', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;
SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='wallet_transactions' AND index_name='idx_reference') =0, 'ALTER TABLE wallet_transactions ADD INDEX idx_reference (reference_id)', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;

CREATE TABLE IF NOT EXISTS core_incidents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id CHAR(24) NOT NULL,
    component VARCHAR(64) NOT NULL,
    error_kind VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS core_client_activity (
    client_id VARCHAR(64) PRIMARY KEY,
    seen_at DATETIME NOT NULL
) ENGINE=InnoDB;
