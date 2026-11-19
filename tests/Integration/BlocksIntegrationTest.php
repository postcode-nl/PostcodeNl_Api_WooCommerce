<?php

namespace PostcodeNl\Tests\Integration;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use PostcodeNl\AddressAutocomplete\BlocksIntegration;
use PostcodeNl\AddressAutocomplete\Main;
use WP_Block_Type_Registry;

/** Block checkout wiring: published settings, frontend scripts, and the inner address blocks. */
final class BlocksIntegrationTest extends TestCase
{
	private const BLOCK_NAMES = [
		'postcode-eu-address-validation/shipping-address-autocomplete',
		'postcode-eu-address-validation/billing-address-autocomplete',
	];

	private const SCRIPT_HANDLES = [
		'shipping-address-autocomplete-frontend',
		'billing-address-autocomplete-frontend',
	];

	public function tear_down(): void
	{
		foreach (self::SCRIPT_HANDLES as $handle)
		{
			wp_deregister_script($handle);
		}

		$blockRegistry = WP_Block_Type_Registry::get_instance();
		foreach (self::BLOCK_NAMES as $name)
		{
			if ($blockRegistry->is_registered($name))
			{
				$blockRegistry->unregister($name);
			}
		}

		parent::tear_down();
	}

	/** @test */
	public function block_checkout_receives_current_settings(): void
	{
		$this->_applyOptions(['displayMode' => 'showAll']);
		Main::getInstance()->loadOptions();

		$registry = new IntegrationRegistry();
		$registry->register(new BlocksIntegration());
		$scriptData = $registry->get_all_registered_script_data();

		// The block frontend reads getSetting('postcode-eu-address-validation_data').
		self::assertSame(['postcode-eu-address-validation_data'], array_keys($scriptData));
		self::assertSame(Main::getInstance()->getSettings(), $scriptData['postcode-eu-address-validation_data']);
		self::assertSame('showAll', $scriptData['postcode-eu-address-validation_data']['displayMode']);
	}

	/** @test */
	public function frontend_scripts_registered_with_autocomplete_library_dependency(): void
	{
		$integration = new BlocksIntegration();
		$integration->initialize();

		self::assertSame(self::SCRIPT_HANDLES, $integration->get_script_handles());
		self::assertSame([], $integration->get_editor_script_handles());

		foreach (self::SCRIPT_HANDLES as $handle)
		{
			self::assertTrue(wp_script_is($handle, 'registered'), $handle);

			$asset = require Main::$pluginDirPath . 'build/' . $handle . '.asset.php';
			$script = wp_scripts()->registered[$handle];
			self::assertSame(
				array_merge($asset['dependencies'], [Main::AUTOCOMPLETE_LIBRARY_HANDLE]),
				$script->deps,
				$handle
			);
			self::assertSame($asset['version'], $script->ver, $handle);
		}
	}

	/** @test */
	public function address_blocks_registered_inside_checkout_address_blocks(): void
	{
		(new BlocksIntegration())->initialize();

		$blockRegistry = WP_Block_Type_Registry::get_instance();
		foreach (['shipping', 'billing'] as $addressType)
		{
			$name = 'postcode-eu-address-validation/' . $addressType . '-address-autocomplete';
			self::assertTrue($blockRegistry->is_registered($name), $name);
			self::assertSame(
				['woocommerce/checkout-' . $addressType . '-address-block'],
				$blockRegistry->get_registered($name)->parent,
				$name
			);
		}
	}
}
