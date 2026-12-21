SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'invoices' AND index_name = 'idx_invoice_client_order') = 0,
    'ALTER TABLE invoices ADD INDEX idx_invoice_client_order (client_id, client_order_id)', 'SELECT 1');
PREPARE core_stmt FROM @ddl;
EXECUTE core_stmt;
DEALLOCATE PREPARE core_stmt;
