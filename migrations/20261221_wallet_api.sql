-- Stop legacy writers and drain holds before applying. Never change a historical balance.
DROP TEMPORARY TABLE IF EXISTS core_wallet_cutover;
CREATE TEMPORARY TABLE core_wallet_cutover (pending TINYINT NOT NULL CHECK (pending = 0));
INSERT INTO core_wallet_cutover SELECT EXISTS(SELECT 1 FROM core_wallet_orders WHERE state='reserved')
    OR EXISTS(SELECT 1 FROM wallets WHERE locked_balance_irr <> 0);
DROP TEMPORARY TABLE core_wallet_cutover;

CREATE TABLE IF NOT EXISTS core_wallet_requests (
    client_id VARBINARY(64) NOT NULL,
    reference_id VARBINARY(100) NOT NULL,
    transaction_id BIGINT UNSIGNED NULL UNIQUE,
    PRIMARY KEY (client_id, reference_id),
    FOREIGN KEY (transaction_id) REFERENCES wallet_transactions(id) ON DELETE CASCADE
) ENGINE=InnoDB;
