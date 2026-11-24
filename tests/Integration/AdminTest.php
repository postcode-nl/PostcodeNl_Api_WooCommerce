<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Options;
use PostcodeNl\AddressAutocomplete\Proxy;

/** Script enqueue, admin notice, plugin action links, and hooks registered at boot. */
final class AdminTest extends TestCase
{
	protected const SETTINGS_SCREEN = 'settings_page_' . Options::MENU_SLUG;

	/** @var array Admin menu globals changed by addPluginPage(), restored in tear_down(). */
	protected $_menuGlobals = [];

	public function set_up(): void
	{
		parent::set_up();

		foreach (['_parent_pages', '_registered_pages', 'submenu', 'admin_page_hooks'] as $name)
		{
			$this->_menuGlobals[$name] = $GLOBALS[$name] ?? null;
		}
	}

	public function tear_down(): void
	{
		foreach ($this->_menuGlobals as $name => $value)
		{
			$GLOBALS[$name] = $value;
		}

		$this->_menuGlobals = [];
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles'] = null;
		$GLOBALS['current_screen'] = null;
		wp_set_current_user(0);

		parent::tear_down();
	}

	/** @test */
	public function inactive_api_registers_library_without_enqueueing_autofill(): void
	{
		$this->_applyOptions(['apiAccountStatus' => 'new']);
		Main::getInstance()->loadOptions();

		Main::getInstance()->enqueueScripts();

		self::assertTrue(wp_style_is(Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'registered'));
		self::assertTrue(wp_script_is(Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'registered'));
		self::assertFalse(wp_script_is(Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'enqueued'));
		self::assertFalse(wp_script_is('postcode-eu-autofill', 'enqueued'));
		self::assertFalse(wp_style_is('postcode-eu-autofill', 'enqueued'));
	}

	/** @test */
	public function active_api_enqueues_autofill_with_inline_settings(): void
	{
		Main::getInstance()->enqueueScripts();

		foreach ([Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'postcode-eu-autofill'] as $handle)
		{
			self::assertTrue(wp_style_is($handle, 'enqueued'), $handle);
			self::assertTrue(wp_script_is($handle, 'enqueued'), $handle);
		}

		self::assertStringStartsWith(
			'const PostcodeEuSettings = ',
			wp_scripts()->get_inline_script_data('postcode-eu-autofill', 'before')
		);
	}

	/** @test */
	public function enqueue_assets_filter_skips_enqueueing_but_keeps_library_registered(): void
	{
		add_filter('postcodenl_enqueue_assets', '__return_false');

		Main::getInstance()->enqueueScripts();

		self::assertTrue(wp_style_is(Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'registered'));
		self::assertTrue(wp_script_is(Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'registered'));

		foreach ([Main::AUTOCOMPLETE_LIBRARY_HANDLE, 'postcode-eu-autofill'] as $handle)
		{
			self::assertFalse(wp_style_is($handle, 'enqueued'), $handle);
			self::assertFalse(wp_script_is($handle, 'enqueued'), $handle);
		}
	}

	/**
	 * @test
	 * @dataProvider accountStatusProvider
	 *
	 * @param string $status Seeded account status.
	 */
	public function admin_style_enqueued_for_any_account_status(string $status): void
	{
		$this->_applyOptions(['apiAccountStatus' => $status]);
		Main::getInstance()->loadOptions();

		Main::getInstance()->enqueueAdminScripts();

		self::assertTrue(wp_style_is('postcode-eu-autofill-admin', 'enqueued'));
	}

	/**
	 * An active and an inactive account.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function accountStatusProvider(): array
	{
		return [
			'active' => ['active'],
			'new'    => ['new'],
		];
	}

	/** @test */
	public function settings_and_account_links_precede_existing_links(): void
	{
		$existing = '<a href="#">Deactivate</a>';

		$links = Main::getInstance()->pluginActionLinks([$existing]);

		self::assertCount(3, $links);
		self::assertStringContainsString(
			'href="' . admin_url('options-general.php?page=' . Options::MENU_SLUG) . '"',
			$links[0]
		);
		self::assertStringContainsString('>Settings<', $links[0]);
		self::assertStringContainsString('href="https://account.postcode.eu"', $links[1]);
		self::assertSame($existing, $links[2]);
	}

	/**
	 * @test
	 * @dataProvider inactiveStatusProvider
	 *
	 * @param string $status Seeded account status.
	 * @param string $description Status description shown in the notice.
	 */
	public function inactive_account_notice_links_to_settings_page(string $status, string $description): void
	{
		$this->_applyOptions(['apiAccountStatus' => $status]);
		Main::getInstance()->loadOptions();
		// menu_page_url() only knows the page once an administrator has registered it.
		wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
		Main::getInstance()->getOptions()->addPluginPage();
		set_current_screen('dashboard');

		$output = $this->_adminNoticeOutput();

		self::assertStringContainsString(Main::NAME . ' status: ' . $description, $output);
		self::assertStringContainsString(
			'href="' . esc_url(admin_url('options-general.php?page=' . Options::MENU_SLUG)) . '"',
			$output
		);
	}

	/**
	 * Every inactive account status with its description.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function inactiveStatusProvider(): array
	{
		return [
			'new'                 => ['new', 'new'],
			'invalid credentials' => ['invalidCredentials', 'invalid key and/or secret'],
			'inactive'            => ['inactive', 'inactive'],
		];
	}

	/**
	 * @test
	 * @dataProvider noNoticeProvider
	 *
	 * @param string $status Seeded account status.
	 * @param string $screen Current admin screen id.
	 */
	public function no_status_notice_on_settings_page_or_for_active_account(string $status, string $screen): void
	{
		$this->_applyOptions(['apiAccountStatus' => $status]);
		Main::getInstance()->loadOptions();
		set_current_screen($screen);

		self::assertSame('', $this->_adminNoticeOutput());
	}

	/**
	 * Screens and statuses that show no status notice.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function noNoticeProvider(): array
	{
		return [
			'inactive on settings page' => ['new', self::SETTINGS_SCREEN],
			'active on dashboard'       => ['active', 'dashboard'],
			'active on settings page'   => ['active', self::SETTINGS_SCREEN],
		];
	}

	/**
	 * @test
	 * @dataProvider bootHookProvider
	 *
	 * @param string $hook Hook name.
	 * @param class-string $class Class of the callback object.
	 * @param string $method Callback method.
	 */
	public function boot_hook_registered(string $hook, string $class, string $method): void
	{
		$matches = array_filter(
			$this->_objectCallbacks($hook),
			static function (array $callback) use ($class, $method): bool {
				// Proxy and Options callbacks stay bound to boot-time instances; match those by class.
				$sameObject = $class === Main::class
					? $callback[0] === Main::getInstance()
					: $callback[0] instanceof $class;

				return $sameObject && $callback[1] === $method;
			}
		);

		self::assertNotEmpty($matches, $hook . ' -> ' . $class . '::' . $method);
	}

	/**
	 * Hooks wordPressInit() registers regardless of the API status.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function bootHookProvider(): array
	{
		$hooks = [
			'woocommerce_default_address_fields'           => [Main::class, 'addressFields'],
			'wp_enqueue_scripts'                           => [Main::class, 'enqueueScripts'],
			'admin_enqueue_scripts'                        => [Main::class, 'enqueueAdminScripts'],
			'woocommerce_after_checkout_validation'        => [Main::class, 'afterCheckoutValidation'],
			'admin_notices'                                => [Main::class, 'adminNotice'],
			'plugin_action_links_' . Main::$pluginFilePath => [Main::class, 'pluginActionLinks'],
			'admin_menu'                                   => [Options::class, 'addPluginPage'],
		];

		$ajaxActions = [
			Proxy::AJAX_AUTOCOMPLETE         => 'autocomplete',
			Proxy::AJAX_GET_DETAILS          => 'getDetails',
			Proxy::AJAX_DUTCH_ADDRESS_LOOKUP => 'dutchAddressLookup',
			Proxy::AJAX_VALIDATE             => 'validate',
		];

		foreach ($ajaxActions as $action => $method)
		{
			$hooks['wp_ajax_' . $action] = [Proxy::class, $method];
			$hooks['wp_ajax_nopriv_' . $action] = [Proxy::class, $method];
		}

		$cases = [];
		foreach ($hooks as $hook => [$class, $method])
		{
			$cases[$hook] = [$hook, $class, $method];
		}

		return $cases;
	}

	/** @test */
	public function blocks_registration_hook_absent_after_inactive_boot(): void
	{
		// wordPressInit() ran at bootstrap with an empty option row, so the API was inactive then.
		self::assertFalse(has_action('woocommerce_blocks_checkout_block_registration'));
	}

	protected function _adminNoticeOutput(): string
	{
		ob_start();
		try
		{
			Main::getInstance()->adminNotice();
		}
		finally
		{
			$output = (string) ob_get_clean();
		}

		return $output;
	}

	/**
	 * @return array<int, array{0: object, 1: string}> Object method callbacks on $hook, any priority.
	 */
	protected function _objectCallbacks(string $hook): array
	{
		global $wp_filter;

		$callbacks = [];
		foreach (isset($wp_filter[$hook]) ? $wp_filter[$hook]->callbacks : [] as $priorityCallbacks)
		{
			foreach ($priorityCallbacks as $callback)
			{
				if (is_array($callback['function']) && is_object($callback['function'][0]))
				{
					$callbacks[] = $callback['function'];
				}
			}
		}

		return $callbacks;
	}
}
