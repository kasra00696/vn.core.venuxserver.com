SET @checkout_column = IF((SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'invoice_integrations' AND column_name = 'direct_checkout') = 0,
    'ALTER TABLE invoice_integrations ADD COLUMN direct_checkout TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE checkout_statement FROM @checkout_column;
EXECUTE checkout_statement;
DEALLOCATE PREPARE checkout_statement;
