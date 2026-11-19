<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Proxy;

/** Settings data the checkout scripts read, plus the address fields they attach to. */
final class SettingsTest extends TestCase
{
	/** @var array<int, string> Address fields added by the plugin, in priority order. */
	protected const ADDRESS_FIELD_KEYS = [
		'postcodeEuAutofillIntl',
		'postcodeEuAutofillNlPostcode',
		'postcodeEuAutofillNlHouseNumberWithAddition',
		'postcodeEuAutofillNlHouseNumberSelect',
	];

	/** @test */
	public function address_fields_added_for_active_api(): void
	{
		$fields = Main::getInstance()->addressFields([]);

		self::assertSame(self::ADDRESS_FIELD_KEYS, array_keys($fields));
		self::assertSame(45, $fields['postcodeEuAutofillIntl']['priority']);
		self::assertSame(46, $fields['postcodeEuAutofillNlPostcode']['priority']);
		self::assertSame(47, $fields['postcodeEuAutofillNlHouseNumberWithAddition']['priority']);
		self::assertSame(48, $fields['postcodeEuAutofillNlHouseNumberSelect']['priority']);

		self::assertSame('text', $fields['postcodeEuAutofillIntl']['type']);
		self::assertSame('text', $fields['postcodeEuAutofillNlPostcode']['type']);
		self::assertSame('text', $fields['postcodeEuAutofillNlHouseNumberWithAddition']['type']);
		self::assertSame('select', $fields['postcodeEuAutofillNlHouseNumberSelect']['type']);

		foreach (self::ADDRESS_FIELD_KEYS as $key)
		{
			self::assertFalse($fields[$key]['required']);
		}
	}

	/** @test */
	public function existing_address_fields_preserved(): void
	{
		$existingField = [
			'type'     => 'text',
			'label'    => 'Existing field',
			'required' => true,
			'priority' => 10,
		];

		$fields = Main::getInstance()->addressFields(['existingField' => $existingField]);

		self::assertSame($existingField, $fields['existingField']);
		self::assertSame(['existingField', ...self::ADDRESS_FIELD_KEYS], array_keys($fields));
	}

	/** @test */
	public function address_fields_untouched_when_api_inactive(): void
	{
		$this->_applyOptions(['apiAccountStatus' => 'new']);
		Main::getInstance()->loadOptions();

		$existingField = [
			'type'     => 'text',
			'label'    => 'Existing field',
			'required' => true,
			'priority' => 10,
		];
		$input = ['existingField' => $existingField];

		$fields = Main::getInstance()->addressFields($input);

		self::assertSame($input, $fields);
		foreach (self::ADDRESS_FIELD_KEYS as $key)
		{
			self::assertArrayNotHasKey($key, $fields);
		}
	}

	/**
	 * @test
	 * @dataProvider actionProvider
	 *
	 * @param string $key Settings action key.
	 * @param string $action Proxy AJAX action the URL must target.
	 */
	public function settings_action_url_targets_proxy_endpoint(string $key, string $action): void
	{
		$url = Main::getInstance()->getSettings()['actions'][$key];

		self::assertStringContainsString('admin-ajax.php', $url);
		self::assertStringContainsString('action=' . $action, $url);
		self::assertStringContainsString('_wpnonce=', $url);

		parse_str(wp_parse_url($url, PHP_URL_QUERY), $query);

		self::assertSame($action, $query['action']);
		self::assertNotFalse(wp_verify_nonce($query['_wpnonce'], Proxy::NONCE_ACTION));
	}

	/**
	 * Settings action keys mapped to the proxy constants they must expose.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function actionProvider(): array
	{
		return [
			'autocomplete'       => ['autocomplete', Proxy::AJAX_AUTOCOMPLETE],
			'get details'        => ['getDetails', Proxy::AJAX_GET_DETAILS],
			'dutch lookup'       => ['dutchAddressLookup', Proxy::AJAX_DUTCH_ADDRESS_LOOKUP],
			'validate'           => ['validate', Proxy::AJAX_VALIDATE],
		];
	}

	/** @test */
	public function enabled_countries_keyed_by_iso2(): void
	{
		$enabledCountries = Main::getInstance()->getSettings()['enabledCountries'];

		// Checkout scripts look countries up by WooCommerce's ISO2 store country.
		self::assertSame(['NL', 'BE'], array_keys($enabledCountries));
		self::assertSame('NLD', $enabledCountries['NL']['iso3']);
	}

	/** @test */
	public function enabled_countries_skip_disabled(): void
	{
		// The settings form persists disabled countries as an ISO3-keyed map.
		$this->_applyOptions(['apiDisabledCountries' => ['BEL' => 'BEL']]);
		Main::getInstance()->loadOptions();

		$enabledCountries = Main::getInstance()->getSettings()['enabledCountries'];

		self::assertArrayHasKey('NL', $enabledCountries);
		self::assertArrayNotHasKey('BE', $enabledCountries);
	}

	/**
	 * @test
	 * @dataProvider overriddenSettingProvider
	 *
	 * @param string $option Option key to override.
	 * @param string $value Value to seed.
	 */
	public function settings_expose_option_values_unchanged(string $option, string $value): void
	{
		$this->_applyOptions([$option => $value]);
		Main::getInstance()->loadOptions();

		self::assertSame($value, Main::getInstance()->getSettings()[$option]);
	}

	/**
	 * Each setting that must come from the option row, with value differing from its default.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function overriddenSettingProvider(): array
	{
		return [
			'display mode'         => ['displayMode', 'showAll'],
			'netherlands mode'     => ['netherlandsMode', 'postcodeOnly'],
			'intl bypass'          => ['allowAutofillIntlBypass', 'y'],
			'po box shipping'      => ['allowPoBoxShipping', 'n'],
		];
	}

	/** @test */
	public function address_field_mapping_defaults(): void
	{
		$mapping = Main::getInstance()->getSettings()['addressFieldMapping'];

		self::assertSame(
			[
				'address_1'           => 'streetAndHouseNumber',
				'address_2'           => null,
				'postcode'            => 'postcode',
				'city'                => 'city',
				'state'               => 'province',
				'street_name'         => 'street',
				'house_number'        => 'houseNumber',
				'house_number_suffix' => 'houseNumberAddition',
			],
			$mapping
		);
	}

	/** @test */
	public function address_field_mapping_filtered(): void
	{
		$filter = static function (array $mapping): array {
			$mapping['address_1'] = 'street';
			$mapping['address_2'] = 'houseNumberAndAddition';

			return $mapping;
		};

		add_filter('postcodenl_address_field_mapping', $filter);
		$mapping = Main::getInstance()->getSettings()['addressFieldMapping'];
		remove_filter('postcodenl_address_field_mapping', $filter);

		self::assertSame('street', $mapping['address_1']);
		self::assertSame('houseNumberAndAddition', $mapping['address_2']);
	}

	/** @test */
	public function local_storage_token_changes_with_timestamp(): void
	{
		$timestamp = 1700000000;

		$this->_applyOptions(['localStorageTimestamp' => $timestamp]);
		Main::getInstance()->loadOptions();

		// '2' is Options::LOCAL_STORAGE_VERSION; bumping it must invalidate stored client data.
		$token = Main::getInstance()->getSettings()['localStorageToken'];
		self::assertSame(hash('crc32', $timestamp . '2'), $token);

		$this->_applyOptions(['localStorageTimestamp' => $timestamp + 1]);
		Main::getInstance()->loadOptions();

		self::assertNotSame($token, Main::getInstance()->getSettings()['localStorageToken']);
	}
}
