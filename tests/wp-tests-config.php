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

// Skip the slow reinstall; WP_UnitTestCase rolls each test back.
if (!defined('WP_INSTALLING'))
{
	require ABSPATH . 'wp-includes/version.php';

	try
	{
		$testDb = @new \mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
		if (!$testDb->connect_errno)
		{
			$result = @$testDb->query(
				"SELECT option_value FROM {$table_prefix}options WHERE option_name = 'db_version'"
			);
			$installedDbVersion = $result ? ($result->fetch_row()[0] ?? null) : null;
			if ((int)$installedDbVersion === (int)$wp_db_version)
			{
				putenv('WP_TESTS_SKIP_INSTALL=1');
			}

			$testDb->close();
		}
	}
	catch (\Throwable $e)
	{
		// Fall through to a fresh install.
	}
}
