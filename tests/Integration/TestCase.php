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

	/** @var callable[] Stubbed HTTP filters added by mockApiResponse(), removed in tear_down(). */
	protected $_httpMockFilters = [];

	public function set_up(): void
	{
		parent::set_up();

		$this->_applyOptions();
		Main::getInstance()->loadOptions();
	}

	public function tear_down(): void
	{
		foreach ($this->_httpMockFilters as $filter)
		{
			remove_filter('pre_http_request', $filter, -10);
		}

		$this->_httpMockFilters = [];

		parent::tear_down();
	}

	/**
	 * @param array $overrides
	 */
	protected function _applyOptions(array $overrides = []): void
	{
		$options = array_merge(static::DEFAULT_OPTIONS, $overrides);

		// Keep the supported-country cache fresh so tests stay offline.
		if (!array_key_exists('apiAccountInfoDateTime', $overrides))
		{
			$options['apiAccountInfoDateTime'] = (new DateTime())->format('Y-m-d H:i:s');
		}

		update_option(static::OPTION_KEY, $options);
	}

	/**
	 * Stub outbound HTTP requests until the current test ends.
	 *
	 * @param int $status HTTP status code to return.
	 * @param string|array $body Raw body, or an array that is JSON encoded.
	 * @param array<string, string> $headers Response headers.
	 * @param callable|null $url_matcher Receives the request URL and arguments; return false to leave that request
	 *                                   unmocked. One-argument closures that only take the URL still work.
	 */
	protected function mockApiResponse(int $status, $body, array $headers = [], ?callable $url_matcher = null): void
	{
		$encodedBody = is_array($body) ? wp_json_encode($body) : (string) $body;

		$filter = static function ($preempt, array $args, string $url) use (
			$status,
			$encodedBody,
			$headers,
			$url_matcher
		) {
			if ($url_matcher !== null && !$url_matcher($url, $args))
			{
				return $preempt;
			}

			return [
				'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary($headers),
				'body'     => $encodedBody,
				'response' => ['code' => $status, 'message' => 'OK'],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter('pre_http_request', $filter, -10, 3);
		$this->_httpMockFilters[] = $filter;
	}

	/**
	 * Fail outbound HTTP requests with a connection timeout until the current test ends.
	 */
	protected function mockTransportError(): void
	{
		$filter = static fn() => new \WP_Error('http_request_failed', 'cURL error 28: timed out');
		add_filter('pre_http_request', $filter, -10);
		$this->_httpMockFilters[] = $filter;
	}
}
