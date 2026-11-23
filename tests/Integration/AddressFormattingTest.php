<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use ReflectionMethod;

/** Street-line and state-code formatting applied to address details before they reach checkout. */
final class AddressFormattingTest extends TestCase
{
	/**
	 * @test
	 * @dataProvider streetLineProvider
	 *
	 * @param array $addressDetails Address details as returned by the API.
	 * @param string $expected Expected street line.
	 */
	public function street_line_follows_country_convention(array $addressDetails, string $expected): void
	{
		self::assertSame($expected, $this->_invokeProxy('_getStreetLine', $addressDetails));
	}

	/**
	 * Address details per country branch with the expected first address line.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function streetLineProvider(): array
	{
		return [
			'LU' => [$this->_streetDetails('LU', 'Rue de Luxembourg', '12'), '12, Rue de Luxembourg'],
			'FR, no building' => [$this->_streetDetails('FR', 'Rue de Rivoli', ''), 'Rue de Rivoli'],
			'GB, no street' => [$this->_streetDetails('GB', '', 'Rose Cottage', null, null), 'Rose Cottage'],
			'GB, named building' => [
				$this->_streetDetails('GB', 'High Street', 'Rose Cottage', null, null),
				'Rose Cottage, High Street',
			],
			'GB, numbered building' => [
				$this->_streetDetails('GB', 'High Street', '10', 10, null),
				'10 High Street',
			],
			'NL' => [$this->_streetDetails('NL', 'Julianastraat', '30 A'), 'Julianastraat 30 A'],
		];
	}

	/**
	 * @test
	 * @dataProvider stateCodeProvider
	 *
	 * @param string $iso3 Country ISO 3166-1 alpha-3 code.
	 * @param array $details Country-specific details block.
	 * @param string|null $expected Expected WooCommerce state code.
	 */
	public function state_code_resolved_from_country_details(string $iso3, array $details, ?string $expected): void
	{
		$addressDetails = ['country' => ['iso3Code' => $iso3], 'details' => $details];

		self::assertSame($expected, $this->_invokeProxy('_getStateCode', $addressDetails));
	}

	/**
	 * Country details with the state code they resolve to.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function stateCodeProvider(): array
	{
		return [
			'CHE canton code' => ['CHE', ['cheCanton' => ['code' => 'ZH']], 'ZH'],
			'ITA territory code' => ['ITA', ['itaTerritory' => ['code' => 'MI']], 'MI'],
			'ESP known province' => ['ESP', ['espProvince' => ['name' => 'Madrid']], 'M'],
			'ESP unknown province' => ['ESP', ['espProvince' => ['name' => 'Atlantis']], null],
			'DEU known state' => ['DEU', ['deuFederalState' => ['name' => 'Bayern']], 'DE-BY'],
			'DEU unknown state' => ['DEU', ['deuFederalState' => ['name' => 'Bavaria']], null],
			'NLD' => ['NLD', [], null],
		];
	}

	/** @test */
	public function unmapped_province_name_logged(): void
	{
		$messages = [];
		$capture = static function (string $message, string $level) use (&$messages): string {
			$messages[] = [$level, $message];

			return $message;
		};
		add_filter('woocommerce_logger_log_message', $capture, 10, 2);

		try
		{
			$this->_invokeProxy('_getStateCode', [
				'country' => ['iso3Code' => 'ESP'],
				'details' => ['espProvince' => ['name' => 'Atlantis']],
			]);
		}
		finally
		{
			remove_filter('woocommerce_logger_log_message', $capture, 10);
		}

		self::assertContains(['warning', 'No WooCommerce state code for ESP province `Atlantis`.'], $messages);
	}

	/** @test */
	public function mapped_state_codes_known_to_woocommerce(): void
	{
		$stateCodes = require Main::$pluginDirPath . 'src/state-codes.php';

		foreach (['ESP' => 'ES', 'DEU' => 'DE'] as $iso3 => $iso2)
		{
			$unknown = array_diff(array_values($stateCodes[$iso3]), array_keys(WC()->countries->get_states($iso2)));

			self::assertSame([], array_values($unknown), $iso3 . ' codes unknown to WooCommerce');
		}
	}

	/**
	 * Invoke a private Proxy formatter on the instance Main holds.
	 *
	 * @param string $method `_getStreetLine` or `_getStateCode`.
	 * @param array $addressDetails Address details passed to the formatter.
	 * @return string|null
	 */
	protected function _invokeProxy(string $method, array $addressDetails): ?string
	{
		$proxy = Main::getInstance()->getProxy();

		return (new ReflectionMethod($proxy, $method))->invoke($proxy, $addressDetails);
	}

	/**
	 * Address details with the keys the street-line formatter reads; GB adds the building details.
	 *
	 * @param string $iso2 Country ISO 3166-1 alpha-2 code.
	 * @param string $street Street name.
	 * @param string $building Building (house number, addition or name).
	 * @param int|null $gbrNumber GB building number.
	 * @param string|null $gbrAddition GB building addition.
	 * @return array
	 */
	protected function _streetDetails(
		string $iso2,
		string $street,
		string $building,
		?int $gbrNumber = null,
		?string $gbrAddition = null
	): array
	{
		$details = [
			'address' => ['street' => $street, 'building' => $building],
			'country' => ['iso2Code' => $iso2],
		];

		if ($iso2 === 'GB')
		{
			$details['details'] = ['gbrBuilding' => ['number' => $gbrNumber, 'addition' => $gbrAddition]];
		}

		return $details;
	}
}
