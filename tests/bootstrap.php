<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package Postcode_Eu_Address_Validation
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$_tests_dir = getenv('WP_TESTS_DIR')
	?: getenv('WP_PHPUNIT__DIR')
	?: rtrim(sys_get_temp_dir(), '/\\') . '/wordpress-tests-lib';

// Forward custom PHPUnit Polyfills configuration to PHPUnit bootstrap file.
$_phpunit_polyfills_path = getenv('WP_TESTS_PHPUNIT_POLYFILLS_PATH');
if ($_phpunit_polyfills_path !== false)
{
	define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_phpunit_polyfills_path);
}

if (!file_exists("{$_tests_dir}/includes/functions.php"))
{
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo 'Could not find the WordPress test library at ' . $_tests_dir . '/includes/functions.php.' . PHP_EOL
		. 'Run composer install (wp-phpunit/wp-phpunit), or set WP_TESTS_DIR / WP_PHPUNIT__DIR to its path.' . PHP_EOL;
	exit(1);
}

require_once "{$_tests_dir}/includes/functions.php";

/**
 * Warn on outbound HTTP requests that no test mocked.
 *
 * `$preempt` is WordPress's short-circuit value: `false` means no filter handled the request, while a response
 * array or `WP_Error` means one did and WordPress returns it instead of requesting. Mocks run at priority -10,
 * ahead of this priority-0 guard, so non-false values pass through untouched; `false` means unmocked.
 *
 * @param false|array|\WP_Error $preempt Short-circuit value from earlier filters.
 * @param array $args Request arguments.
 * @param string $url Request URL.
 * @return false|array|\WP_Error
 */
tests_add_filter('pre_http_request', static function ($preempt, array $args, string $url) {
	if ($preempt === false)
	{
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		trigger_error('Unexpected HTTP request in tests: ' . $url, E_USER_WARNING);
	}

	return $preempt;
}, 0, 3);

// Load WooCommerce and the plugin under test.
tests_add_filter('muplugins_loaded', static function () {
	require WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';

	// WooCommerce is loaded but not activated, so run its installer to create the
	// wptests_* tables; after_setup_theme runs before WooCommerce's init queries.
	add_action('after_setup_theme', static function () {
		if (class_exists('WC_Install'))
		{
			// The installer schedules actions before Action Scheduler's data store initializes on `init`.
			$silenceScheduler = static function (bool $trigger, string $function): bool {
				return in_array($function, ['as_schedule_single_action', 'as_next_scheduled_action'], true)
					? false
					: $trigger;
			};
			add_filter('doing_it_wrong_trigger_error', $silenceScheduler, 10, 2);
			WC_Install::install();
			remove_filter('doing_it_wrong_trigger_error', $silenceScheduler, 10);
		}
	});

	require dirname(__DIR__) . '/postcode-eu-address-validation.php';
});

// Start up the WP testing environment.
require "{$_tests_dir}/includes/bootstrap.php";
