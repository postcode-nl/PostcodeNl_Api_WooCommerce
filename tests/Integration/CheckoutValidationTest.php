<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;

/** Which checkout required-field errors the plugin replaces, and when it leaves them alone. */
final class CheckoutValidationTest extends TestCase
{
	protected const BILLING_SELECT_MESSAGE = '<strong>Please enter and select a billing address.</strong>';
	protected const BILLING_POSTCODE_MESSAGE = '<strong>Please enter a postcode and house number for the '
		. 'billing address.</strong>';
	protected const SHIPPING_SELECT_MESSAGE = '<strong>Please enter and select a shipping address.</strong>';
	protected const SHIPPING_POSTCODE_MESSAGE = '<strong>Please enter a postcode and house number for the '
		. 'shipping address.</strong>';

	/**
	 * @test
	 * @dataProvider validation_off_options_provider
	 *
	 * @param array<string, string> $overrides Plugin settings that disable validation.
	 */
	public function checkout_errors_stay_untouched_when_validation_off(array $overrides): void
	{
		$this->_applyOptions($overrides);
		Main::getInstance()->loadOptions();

		$errors = new \WP_Error();
		$errors->add('billing_address_1_required', 'Address required.');

		Main::getInstance()->afterCheckoutValidation(
			[
				'billing_country'  => 'NL',
				'shipping_country' => 'NL',
			],
			$errors
		);

		self::assertSame(['billing_address_1_required'], $errors->get_error_codes());
		self::assertSame([], $errors->get_error_messages('validation'));
	}

	/**
	 * Settings combinations under which the plugin leaves checkout errors alone.
	 *
	 * @return array<string, array<int, array<string, string>>>
	 */
	public function validation_off_options_provider(): array
	{
		return [
			'inactive account'        => [['apiAccountStatus' => 'new']],
			'editable address fields' => [['displayMode' => 'showAll']],
		];
	}

	/**
	 * @test
	 * @dataProvider supported_country_required_field_cases_provider
	 *
	 * @param array<string, string> $overrides Plugin settings for the case.
	 * @param array<string, string> $fields Posted checkout fields, keyed by field name.
	 * @param string $seededCode Error code WooCommerce added for the missing required field.
	 * @param string $expectedMessage Message the plugin is expected to replace it with.
	 */
	public function supported_country_required_field_becomes_single_validation_message(
		array $overrides,
		array $fields,
		string $seededCode,
		string $expectedMessage
	): void
	{
		$this->_applyOptions($overrides);
		Main::getInstance()->loadOptions();

		$errors = new \WP_Error();
		$errors->add($seededCode, 'Required.');
		$errors->add('some_other_error', 'Other.');

		Main::getInstance()->afterCheckoutValidation($fields, $errors);

		self::assertSame(['some_other_error', 'validation'], $errors->get_error_codes());
		self::assertSame([$expectedMessage], $errors->get_error_messages('validation'));
	}

	/**
	 * Supported country/mode combinations, each with one seeded required-field error.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function supported_country_required_field_cases_provider(): array
	{
		return [
			'billing default NL'         => [
				['netherlandsMode' => 'default'],
				['billing_country' => 'NL', 'shipping_country' => 'DE'],
				'billing_address_1_required',
				self::BILLING_SELECT_MESSAGE,
			],
			'billing postcodeOnly NL'    => [
				['netherlandsMode' => 'postcodeOnly'],
				['billing_country' => 'NL', 'shipping_country' => 'DE'],
				'billing_postcode_required',
				self::BILLING_POSTCODE_MESSAGE,
			],
			'billing default BE'         => [
				['netherlandsMode' => 'default'],
				['billing_country' => 'BE', 'shipping_country' => 'DE'],
				'billing_city_required',
				self::BILLING_SELECT_MESSAGE,
			],
			'billing postcodeOnly BE'    => [
				['netherlandsMode' => 'postcodeOnly'],
				['billing_country' => 'BE', 'shipping_country' => 'DE'],
				'billing_address_1_required',
				self::BILLING_SELECT_MESSAGE,
			],
			'shipping default NL'        => [
				['netherlandsMode' => 'default'],
				['billing_country' => 'DE', 'shipping_country' => 'NL'],
				'shipping_address_1_required',
				self::SHIPPING_SELECT_MESSAGE,
			],
			'shipping postcodeOnly NL'   => [
				['netherlandsMode' => 'postcodeOnly'],
				['billing_country' => 'DE', 'shipping_country' => 'NL'],
				'shipping_city_required',
				self::SHIPPING_POSTCODE_MESSAGE,
			],
			'shipping default BE'        => [
				['netherlandsMode' => 'default'],
				['billing_country' => 'DE', 'shipping_country' => 'BE'],
				'shipping_postcode_required',
				self::SHIPPING_SELECT_MESSAGE,
			],
			'shipping postcodeOnly BE'   => [
				['netherlandsMode' => 'postcodeOnly'],
				['billing_country' => 'DE', 'shipping_country' => 'BE'],
				'shipping_address_1_required',
				self::SHIPPING_SELECT_MESSAGE,
			],
		];
	}

	/** @test */
	public function unsupported_country_required_field_errors_stay(): void
	{
		$errors = new \WP_Error();
		$errors->add('billing_address_1_required', 'Required.');
		$errors->add('shipping_postcode_required', 'Required.');

		Main::getInstance()->afterCheckoutValidation(
			[
				'billing_country'  => 'DE',
				'shipping_country' => 'DE',
			],
			$errors
		);

		self::assertSame(
			['billing_address_1_required', 'shipping_postcode_required'],
			$errors->get_error_codes()
		);
		self::assertSame([], $errors->get_error_messages('validation'));
	}

	/** @test */
	public function supported_country_without_required_codes_adds_nothing(): void
	{
		$errors = new \WP_Error();
		$errors->add('some_other_error', 'Other.');

		Main::getInstance()->afterCheckoutValidation(
			[
				'billing_country'  => 'NL',
				'shipping_country' => 'BE',
			],
			$errors
		);

		self::assertSame(['some_other_error'], $errors->get_error_codes());
		self::assertSame([], $errors->get_error_messages('validation'));
	}

	/** @test */
	public function billing_and_shipping_both_missing_fields_get_both_sentences(): void
	{
		$errors = new \WP_Error();
		$errors->add('billing_address_1_required', 'Required.');
		$errors->add('shipping_postcode_required', 'Required.');

		Main::getInstance()->afterCheckoutValidation(
			[
				'billing_country'  => 'NL',
				'shipping_country' => 'NL',
			],
			$errors
		);

		self::assertSame(['validation'], $errors->get_error_codes());
		self::assertSame(
			[self::BILLING_SELECT_MESSAGE, self::SHIPPING_SELECT_MESSAGE],
			$errors->get_error_messages('validation')
		);
	}
}
