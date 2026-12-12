CREATE TABLE IF NOT EXISTS wallet_adjustment_requests (
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transaction_id BIGINT UNSIGNED DEFAULT NULL
) ENGINE=InnoDB;
