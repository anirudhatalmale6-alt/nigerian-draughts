<?php
// Local test settings only (SQLite file, no real email).
define('NDC_DSN', 'sqlite:' . sys_get_temp_dir() . '/ndc-test.sqlite');
define('NDC_DB_USER', null);
define('NDC_DB_PASS', null);
define('NDC_OWNER_EMAIL', 'owner@example.test');
define('NDC_MAIL_FROM', 'club@example.test');
define('NDC_SALT', 'test-salt');
define('NDC_ADMIN_EMAILS', 'admin@example.test');
define('NDC_SITE', getenv('NDC_SITE') ?: 'http://127.0.0.1');
