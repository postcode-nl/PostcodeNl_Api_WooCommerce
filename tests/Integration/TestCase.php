<?php

namespace PostcodeNl\Tests\Integration;

use DateTime;
use PostcodeNl\AddressAutocomplete\Main;
use WP_UnitTestCase;

/** Seeds plugin options and reloads the Main singleton before each test. */
abstract class TestCase extends WP_UnitTestCase
{
	/** @var string Must match the protected Options::OPTION_KEY. */
	protected const OPTION_KEY = '_postcodenl_address_autocomplete_options';

	/** @var array Options applied before every test, minus overrides. */
	protected const DEFAULT_OPTIONS = [
		'apiKey'                  => 'test-api-key',
		'apiSecret'               => 'test-api-secret',
		'apiAccountStatus'        => 'active',
		'supportedCountries'      => '[{"iso2":"NL","iso3":"NLD","name":"Netherlands"},'
			. '{"iso2":"BE","iso3":"BEL","name":"Belgium"}]',
		'displayMode'             => 'default',
		'netherlandsMode'         => 'default',
		'allowPoBoxShipping'      => 'y',
		'allowAutofillIntlBypass' => 'n',
	];

	public function set_up(): void
	{
		parent::set_up();

		$this->_seed_options();
		Main::getInstance()->loadOptions();
	}

	/**
	 * @param array $overrides
	 */
	protected function _seed_options(array $overrides = []): void
	{
		$options = array_merge(static::DEFAULT_OPTIONS, $overrides);

		// Keep the supported-country cache fresh so tests stay offline.
		if (!array_key_exists('apiAccountInfoDateTime', $overrides))
		{
			$options['apiAccountInfoDateTime'] = (new DateTime())->format('Y-m-d H:i:s');
		}

		update_option(static::OPTION_KEY, $options);
	}
}
