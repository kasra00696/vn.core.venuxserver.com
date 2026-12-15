<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../config/database.php';
if (!str_starts_with(DB_NAME,'venux_test_') || !getenv('WEB_TEST_PASSWORD')) exit(1);
getDBConnection()->prepare('INSERT INTO admins(username,email,password_hash,display_name) VALUES (?,?,?,?)')
    ->execute(['webtester','webtester@example.test',password_hash(getenv('WEB_TEST_PASSWORD'),PASSWORD_DEFAULT),'Test operator']);
