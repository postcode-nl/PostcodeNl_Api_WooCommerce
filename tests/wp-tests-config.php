<?php
/**
 * WordPress PHPUnit test configuration.
 *
 * Loaded by the WP PHPUnit library via the WP_PHPUNIT__TESTS_CONFIG environment
 * variable (set in compose.yaml). Points the core test suite at the dedicated
 * `wordpress_test` database in the compose `db` service.
 *
 * @package Postcode_Eu_Address_Validation
 */

define('DB_NAME', getenv('WP_TESTS_DB_NAME') ?: 'wordpress_test');
define('DB_USER', getenv('WORDPRESS_DB_USER') ?: 'wp');
define('DB_PASSWORD', getenv('WORDPRESS_DB_PASSWORD') ?: 'password');
define('DB_HOST', getenv('WORDPRESS_DB_HOST') ?: 'db');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');

define('ABSPATH', '/var/www/html/');

define('WP_TESTS_DOMAIN', 'example.org');
define('WP_TESTS_EMAIL', 'admin@example.org');
define('WP_TESTS_TITLE', 'Test Blog');

define('WP_PHP_BINARY', getenv('WP_PHP_BINARY') ?: PHP_BINARY);

define('WP_DEBUG', true);

$table_prefix = 'wptests_';
