<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Options;

/** Sanity test that the plugin boots inside WordPress + WooCommerce. */
final class MainTest extends TestCase
{
	/** @test */
	public function plugin_boots_and_exposes_singleton(): void
	{
		self::assertInstanceOf(Main::class, Main::getInstance());
		self::assertInstanceOf(Options::class, Main::getInstance()->getOptions());
	}

	/** @test */
	public function stored_credentials_loaded_from_option(): void
	{
		$this->_applyOptions([
			'apiKey'    => 'key-123',
			'apiSecret' => 'secret-456',
		]);
		Main::getInstance()->loadOptions();

		self::assertSame('key-123', Main::getInstance()->getOptions()->apiKey);
		self::assertSame('secret-456', Main::getInstance()->getOptions()->apiSecret);
	}

	/** @test */
	public function api_considered_active_for_active_account(): void
	{
		self::assertTrue(Main::getInstance()->getOptions()->isApiActive());
	}

	/** @test */
	public function address_fields_added_when_api_active(): void
	{
		$fields = Main::getInstance()->addressFields([]);

		self::assertArrayHasKey('postcodeEuAutofillIntl', $fields);
		self::assertArrayHasKey('postcodeEuAutofillNlPostcode', $fields);
	}
}
