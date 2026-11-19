<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\ApiClient;
use PostcodeNl\AddressAutocomplete\Exception\AuthenticationException;
use PostcodeNl\AddressAutocomplete\Exception\BadRequestException;
use PostcodeNl\AddressAutocomplete\Exception\ForbiddenException;
use PostcodeNl\AddressAutocomplete\Exception\InvalidJsonResponseException;
use PostcodeNl\AddressAutocomplete\Exception\InvalidPostcodeException;
use PostcodeNl\AddressAutocomplete\Exception\InvalidSessionValueException;
use PostcodeNl\AddressAutocomplete\Exception\NotFoundException;
use PostcodeNl\AddressAutocomplete\Exception\RemoteRequestException;
use PostcodeNl\AddressAutocomplete\Exception\ServerUnavailableException;
use PostcodeNl\AddressAutocomplete\Exception\TooManyRequestsException;
use PostcodeNl\AddressAutocomplete\Exception\UnexpectedException;
use PostcodeNl\AddressAutocomplete\Main;

/** HTTP status mapping, input validation, and request shape of the API client. */
final class ApiClientTest extends TestCase
{
	protected const SESSION = 'session-1234';

	/** @var ApiClient */
	protected $_client;

	/** @var array<int, array{url: string, args: array}> Requests seen by the mock. */
	protected $_requests = [];

	public function set_up(): void
	{
		parent::set_up();

		$this->_client = new ApiClient('test-key', 'test-secret');
	}

	public function tear_down(): void
	{
		unset($_SERVER['HTTP_X_WC_CHECKOUT_TYPE']);

		parent::tear_down();
	}

	/**
	 * @test
	 * @dataProvider postcodeFormatProvider
	 *
	 * @param string $postcode Postcode to check.
	 * @param bool $expected Whether the format is valid.
	 */
	public function dutch_postcode_format_checked_without_trimming(string $postcode, bool $expected): void
	{
		self::assertSame($expected, $this->_client->isValidDutchPostcodeFormat($postcode));
	}

	/**
	 * Valid and invalid Dutch postcode spellings.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function postcodeFormatProvider(): array
	{
		return [
			'compact'           => ['1234AB', true],
			'spaced'            => ['1234 AB', true],
			'lowercase'         => ['1234ab', true],
			'spaced lowercase'  => ['1234 ab', true],
			'leading zero'      => ['0234AB', false],
			'one letter'        => ['1234A', false],
			'five digits'       => ['12345AB', false],
			'three letters'     => ['1234 ABC', false],
			'empty'             => ['', false],
			'trailing space'    => ['1234AB ', false],
		];
	}

	/**
	 * @test
	 * @dataProvider postcodeLookupProvider
	 *
	 * @param callable $call Calls the client with a malformed postcode.
	 */
	public function malformed_postcode_rejected_before_request(callable $call): void
	{
		$this->_mockCapturing(200, []);

		try
		{
			$call($this->_client);
			self::fail('No InvalidPostcodeException thrown.');
		}
		catch (InvalidPostcodeException $e)
		{
			self::assertSame([], $this->_requests);
		}
	}

	/**
	 * Both methods that validate a Dutch postcode.
	 *
	 * @return array<string, array<int, callable>>
	 */
	public function postcodeLookupProvider(): array
	{
		return [
			'address by postcode' => [static fn(ApiClient $c): array => $c->dutchAddressByPostcode('0234 AB', 1)],
			'postcode ranges'     => [static fn(ApiClient $c): array => $c->dutchAddressPostcodeRanges('0234 AB')],
		];
	}

	/**
	 * @test
	 * @dataProvider sessionProvider
	 *
	 * @param string $session Session header value.
	 * @param bool $valid Whether the value matches the session pattern.
	 */
	public function session_value_validated_before_request(string $session, bool $valid): void
	{
		$this->_mockCapturing(200, []);

		$rejected = false;
		try
		{
			$this->_client->internationalGetDetails('context', $session);
		}
		catch (InvalidSessionValueException $e)
		{
			$rejected = true;
		}

		self::assertSame(!$valid, $rejected);
		self::assertSame(
			$valid ? [$session] : [],
			array_map(
				static fn(array $request): ?string => $request['args']['headers'][ApiClient::SESSION_HEADER_KEY] ?? null,
				$this->_requests
			)
		);
	}

	/**
	 * Session values at and past the length and character limits.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function sessionProvider(): array
	{
		return [
			'8 alphanumerics' => ['abcd1234', true],
			'64 characters'   => [str_repeat('a', 64), true],
			'punctuation'     => ['abc-def_g.h', true],
			'mixed case'      => ['AbCdEfGh', true],
			'7 characters'    => ['abcdefg', false],
			'65 characters'   => [str_repeat('a', 65), false],
			'space'           => ['abcd 1234', false],
			'slash'           => ['abcd/1234', false],
			'empty'           => ['', false],
		];
	}

	/** @test */
	public function successful_response_decoded_and_headers_kept(): void
	{
		$this->mockApiResponse(200, ['hasAccess' => true, 'name' => 'Test Account'], ['X-Remaining' => '5']);

		self::assertSame(['hasAccess' => true, 'name' => 'Test Account'], $this->_client->accountInfo());
		self::assertSame(['x-remaining' => '5'], $this->_client->getApiCallResponseHeaders());
	}

	/**
	 * @test
	 * @dataProvider failedStatusProvider
	 *
	 * @param int $status HTTP status code.
	 * @param string $body Raw response body.
	 * @param class-string<\Throwable> $exception Expected exception class.
	 */
	public function failed_response_mapped_to_exception(int $status, string $body, string $exception): void
	{
		$this->mockApiResponse($status, $body);

		$this->expectException($exception);

		// Source issue 8: 429 and 503 concatenate the response array into the message.
		$this->_callWithSuppressedArrayToStringWarning(fn(): array => $this->_client->accountInfo());
	}

	/**
	 * Responses that must not come back as an array.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function failedStatusProvider(): array
	{
		return [
			'200 JSON string' => [200, '"hello"', InvalidJsonResponseException::class],
			'200 JSON null'   => [200, 'null', InvalidJsonResponseException::class],
			'200 empty body'  => [200, '', InvalidJsonResponseException::class],
			'400'             => [400, '{}', BadRequestException::class],
			'401'             => [401, '{}', AuthenticationException::class],
			'403'             => [403, '{}', ForbiddenException::class],
			'404'             => [404, '{}', NotFoundException::class],
			'429'             => [429, '{}', TooManyRequestsException::class],
			'503'             => [503, '{}', ServerUnavailableException::class],
			'500'             => [500, '{}', UnexpectedException::class],
			'418'             => [418, '{}', UnexpectedException::class],
		];
	}

	/** @test */
	public function transport_error_becomes_remote_request_exception(): void
	{
		$filter = static fn() => new \WP_Error('http_request_failed', 'cURL error 28: timed out');
		add_filter('pre_http_request', $filter, -10);
		$this->_httpMockFilters[] = $filter;

		$this->expectException(RemoteRequestException::class);
		$this->expectExceptionMessage('Connection error number `http_request_failed`: `cURL error 28: timed out`.');

		$this->_client->accountInfo();
	}

	/** @test */
	public function request_sends_credentials_referer_and_timeout(): void
	{
		$this->_mockCapturing(200, []);

		$this->_client->accountInfo();

		self::assertCount(1, $this->_requests);
		$args = $this->_requests[0]['args'];
		self::assertSame('Basic ' . base64_encode('test-key:test-secret'), $args['headers']['Authorization']);
		self::assertSame(home_url(), $args['headers']['Referer']);
		self::assertSame(5, $args['timeout']);
		self::assertArrayNotHasKey(ApiClient::SESSION_HEADER_KEY, $args['headers']);
	}

	/**
	 * @test
	 * @dataProvider checkoutTypeProvider
	 *
	 * @param string|null $checkoutType Value of the X-WC-Checkout-Type request header, null when absent.
	 * @param string $expected Checkout type segment in the User-Agent.
	 */
	public function user_agent_reports_versions_and_checkout_type(?string $checkoutType, string $expected): void
	{
		if ($checkoutType !== null)
		{
			$_SERVER['HTTP_X_WC_CHECKOUT_TYPE'] = $checkoutType;
		}

		$this->_mockCapturing(200, []);

		$this->_client->accountInfo();

		self::assertSame(
			sprintf(
				'WordPress/%s WooCommerce/%s/%s PostcodeNl-WooCommerce/%s PHP/%s',
				get_bloginfo('version'),
				$expected,
				WC()->version,
				Main::VERSION,
				PHP_VERSION
			),
			$this->_requests[0]['args']['user-agent']
		);
	}

	/**
	 * Checkout type header present or absent.
	 *
	 * @return array<string, array<int, string|null>>
	 */
	public function checkoutTypeProvider(): array
	{
		return [
			'header absent' => [null, 'Unknown'],
			'blocks'        => ['blocks', 'blocks'],
		];
	}

	/**
	 * @test
	 * @dataProvider endpointProvider
	 *
	 * @param callable $call Calls one client endpoint.
	 * @param string $path Expected path and query after the server URL.
	 */
	public function endpoint_requests_expected_url(callable $call, string $path): void
	{
		$this->_mockCapturing(200, []);

		$call($this->_client);

		self::assertSame(['https://api.postcode.eu/' . $path], array_column($this->_requests, 'url'));
	}

	/**
	 * Every endpoint with its URL; segments are rawurlencoded.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function endpointProvider(): array
	{
		$session = self::SESSION;

		return [
			'autocomplete' => [
				static fn(ApiClient $c): array => $c->internationalAutocomplete('NLD', 'Dam 1', $session, 'nl'),
				'international/v1/autocomplete/NLD/Dam%201/nl/paged',
			],
			'autocomplete without language' => [
				static fn(ApiClient $c): array => $c->internationalAutocomplete('NLD', 'Dam 1', $session),
				'international/v1/autocomplete/NLD/Dam%201//paged',
			],
			'details' => [
				static fn(ApiClient $c): array => $c->internationalGetDetails('NLD:a/b', $session),
				'international/v1/address/NLD%3Aa%2Fb',
			],
			'supported countries' => [
				static fn(ApiClient $c): array => $c->internationalGetSupportedCountries(),
				'international/v1/supported-countries',
			],
			'postcode, padded, without addition' => [
				static fn(ApiClient $c): array => $c->dutchAddressByPostcode(' 1234AB ', 1),
				'nl/v1/addresses/postcode/1234AB/1',
			],
			'postcode with addition' => [
				static fn(ApiClient $c): array => $c->dutchAddressByPostcode('1234 AB', 12, 'A 2'),
				'nl/v1/addresses/postcode/1234%20AB/12/A%202',
			],
			'postcode ranges, padded' => [
				static fn(ApiClient $c): array => $c->dutchAddressPostcodeRanges(' 1234AB '),
				'nl/v1/postcode-ranges/postcode/1234AB',
			],
			'account' => [
				static fn(ApiClient $c): array => $c->accountInfo(),
				'account/v1/info',
			],
			'validate, null params omitted' => [
				static fn(ApiClient $c): array => $c->validate('NL', '1234 AB', null, 'Dam', null, 'NH', 'Dam 1'),
				'international/v1/validate/nl?postcode=1234%20AB&street=Dam&region=NH&streetAndBuilding=Dam%201',
			],
			'validate, every param' => [
				static fn(ApiClient $c): array => $c->validate('BE', '1000', 'Brussel', 'Rue', '1', 'BRU', 'Rue 1'),
				'international/v1/validate/be?postcode=1000&locality=Brussel&street=Rue&building=1&region=BRU'
					. '&streetAndBuilding=Rue%201',
			],
			// Current behaviour: an empty query still appends the separator.
			'validate, no params' => [
				static fn(ApiClient $c): array => $c->validate('NL'),
				'international/v1/validate/nl?',
			],
			'RD' => [
				static fn(ApiClient $c): array => $c->dutchAddressRD(155000.5, 463000.25),
				'nl/v1/addresses/rd/155000.5/463000.25',
			],
			'lat/lon' => [
				static fn(ApiClient $c): array => $c->dutchAddressLatLon(52.37, 4.89),
				'nl/v1/addresses/latlon/52.37/4.89',
			],
			'BAG number designation' => [
				static fn(ApiClient $c): array => $c->dutchAddressBagNumberDesignation('0363200000218908'),
				'nl/v1/addresses/bag/number-designation/0363200000218908',
			],
			'BAG addressable object' => [
				static fn(ApiClient $c): array => $c->dutchAddressBagAddressableObject('0363010000696734'),
				'nl/v1/addresses/bag/addressable-object/0363010000696734',
			],
		];
	}

	/** @test */
	public function unavailable_unexpected_and_forbidden_exceptions_carry_status_codes(): void
	{
		self::assertSame(503, (new ServerUnavailableException())->getCode());
		self::assertSame(503, (new UnexpectedException())->getCode());
		self::assertSame(403, (new ForbiddenException())->getCode());
	}

	/**
	 * Mock every request with the given response and record its URL and arguments in $_requests.
	 *
	 * @param int $status HTTP status code to return.
	 * @param string|array $body Raw body, or an array that is JSON encoded.
	 */
	protected function _mockCapturing(int $status, $body): void
	{
		$this->mockApiResponse($status, $body, [], function (string $url, array $args): bool {
			$this->_requests[] = ['url' => $url, 'args' => $args];

			return true;
		});
	}
}
