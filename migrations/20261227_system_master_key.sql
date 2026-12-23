SET @master_key_ddl = IF((SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'core_system_keys' AND column_name = 'active_master') = 0,
    'ALTER TABLE core_system_keys MODIFY expires_at DATETIME NULL, MODIFY scopes TEXT NULL,
        ADD COLUMN active_master TINYINT GENERATED ALWAYS AS (IF(revoked_at IS NULL AND expires_at IS NULL, 1, NULL)) STORED,
        ADD UNIQUE INDEX uniq_active_system_master (active_master)', 'DO 0');
PREPARE master_key_statement FROM @master_key_ddl;
EXECUTE master_key_statement;
DEALLOCATE PREPARE master_key_statement;

-- Keep the existing internal master when possible, without widening the permissions of an issued secret.
SET @retained_master_id = (
    SELECT k.id FROM core_system_keys k
    LEFT JOIN admins a ON a.id = k.owner_id AND a.role = 'super_admin' AND a.status = 'active'
    WHERE k.active_master = 1 OR (a.id IS NOT NULL AND k.revoked_at IS NULL AND k.expires_at > NOW())
    ORDER BY (k.active_master IS NOT NULL) DESC, (k.client_id = 'system.admin' AND k.label = 'master') DESC,
        (k.client_id = 'system.admin') DESC, k.id DESC
    LIMIT 1
);
UPDATE core_system_keys
SET expires_at = IF(id <=> @retained_master_id, NULL, expires_at),
    revoked_at = IF(id <=> @retained_master_id, NULL, NOW())
WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW());
