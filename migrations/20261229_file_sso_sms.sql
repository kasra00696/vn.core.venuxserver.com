-- SMS enrolment also applies to trusted services defined in the private configuration file.
SET @sso_sms_fk = (SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sso_sms_clients'
    AND COLUMN_NAME = 'client_id' AND REFERENCED_TABLE_NAME = 'sso_services' LIMIT 1);
SET @sso_sms_ddl = IF(@sso_sms_fk IS NULL, 'DO 0',
    CONCAT('ALTER TABLE sso_sms_clients DROP FOREIGN KEY `', REPLACE(@sso_sms_fk, '`', '``'), '`'));
PREPARE sso_sms_migration FROM @sso_sms_ddl;
EXECUTE sso_sms_migration;
DEALLOCATE PREPARE sso_sms_migration;
