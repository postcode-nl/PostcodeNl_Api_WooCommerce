<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Exception\BadRequestException;
use PostcodeNl\AddressAutocomplete\Exception\Exception;
use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Proxy;
use WPDieException;

/** AJAX proxy guards: nonce, session, input checks, and which API failures mark the API down. */
final class ProxyTest extends TestCase
{
	protected const SESSION_SERVER_KEY = 'HTTP_X_AUTOCOMPLETE_SESSION';
	protected const GET_KEYS = ['context', 'term', 'postcode', 'houseNumberAndAddition', 'country'];

	/** @var string[] URLs requested through the capturing mock. */
	protected $_requestedUrls = [];

	public function set_up(): void
	{
		parent::set_up();

		$_GET['context'] = 'nld';
		$_GET['term'] = base64_encode('Dam 1');
		$_GET['postcode'] = '1234AB';
		$_GET['houseNumberAndAddition'] = '1';
		$_GET['country'] = 'NL';
	}

	public function tear_down(): void
	{
		foreach (self::GET_KEYS as $key)
		{
			unset($_GET[$key]);
		}

		unset($_REQUEST['_wpnonce'], $_SERVER[self::SESSION_SERVER_KEY]);

		parent::tear_down();
	}

	/**
	 * @test
	 * @dataProvider endpointNonceProvider
	 *
	 * @param string $method Proxy endpoint method.
	 * @param string|null $nonce Posted nonce, null when absent.
	 */
	public function bad_nonce_rejected_before_request(string $method, ?string $nonce): void
	{
		if ($nonce !== null)
		{
			$_REQUEST['_wpnonce'] = $nonce;
		}

		$_SERVER[self::SESSION_SERVER_KEY] = 'session-1234';
		$this->_mockCapturing(401, []);

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), $method]);

		self::assertSame(['error' => true, 'message' => 'Invalid or missing nonce.'], $response);
		self::assertSame([], $this->_requestedUrls);
	}

	/**
	 * Every AJAX endpoint with a missing and a wrong nonce.
	 *
	 * @return array<string, array<int, string|null>>
	 */
	public function endpointNonceProvider(): array
	{
		$cases = [];
		foreach (['autocomplete', 'getDetails', 'dutchAddressLookup', 'validate'] as $method)
		{
			$cases[$method . ', missing'] = [$method, null];
			$cases[$method . ', wrong'] = [$method, 'wrong-nonce'];
		}

		return $cases;
	}

	/**
	 * @test
	 * @dataProvider sessionEndpointProvider
	 *
	 * @param string $method Proxy endpoint method.
	 */
	public function missing_session_header_escapes_as_plugin_exception(string $method): void
	{
		$this->_useValidNonce();

		// Source issue 6: thrown outside the endpoint's try, so it skips _handleException() and the JSON error.
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('X-Autocomplete-Session');

		Main::getInstance()->getProxy()->$method();
	}

	/**
	 * Endpoints that require the session header.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function sessionEndpointProvider(): array
	{
		return [
			'autocomplete' => ['autocomplete'],
			'details'      => ['getDetails'],
		];
	}

	/** @test */
	public function malformed_session_rejected_without_request_or_api_down(): void
	{
		$this->_useValidNonce();
		$_SERVER[self::SESSION_SERVER_KEY] = 'bad';
		$this->_mockCapturing(401, []);

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'autocomplete']);

		self::assertTrue($response['error']);
		self::assertStringContainsString('Session value `bad` does not conform', $response['message']);
		self::assertSame([], $this->_requestedUrls);
		self::assertSame(0, $this->_failedCount());
	}

	/**
	 * @test
	 * @dataProvider apiStatusProvider
	 *
	 * @param int $status HTTP status code returned by the API.
	 * @param class-string<\Throwable> $thrown Exception that leaves the proxy.
	 * @param int $failedCount Expected apiFailedCount in the option row.
	 */
	public function api_failure_reported_and_outage_recorded(int $status, string $thrown, int $failedCount): void
	{
		$this->_useValidNonce();
		$_SERVER[self::SESSION_SERVER_KEY] = 'session-1234';
		$this->mockApiResponse($status, '{}');
		$proxy = Main::getInstance()->getProxy();

		$caught = null;
		try
		{
			// Source issue 8: 429 and 503 concatenate the response array into the message.
			$this->_callWithSuppressedArrayToStringWarning(static function () use ($proxy): void {
				$proxy->autocomplete();
			});
		}
		catch (WPDieException | BadRequestException $e)
		{
			$caught = $e;
		}

		self::assertInstanceOf($thrown, $caught);
		if ($caught instanceof WPDieException)
		{
			self::assertTrue(json_decode($caught->getMessage(), true)['error']);
		}

		self::assertSame($failedCount, $this->_failedCount());
	}

	/**
	 * API status codes with the proxy outcome and whether the API is marked down.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function apiStatusProvider(): array
	{
		return [
			'401' => [401, WPDieException::class, 0],
			'403' => [403, WPDieException::class, 0],
			'404' => [404, WPDieException::class, 0],
			'429' => [429, WPDieException::class, 0],
			'503' => [503, WPDieException::class, 1],
			// Source issue 3: UnexpectedException has code 503, so it counts as an outage.
			'500' => [500, WPDieException::class, 1],
			// Source issue 4: BadRequestException is not in the logged list and is rethrown.
			'400' => [400, BadRequestException::class, 0],
		];
	}

	/**
	 * @test
	 * @dataProvider badHouseNumberProvider
	 *
	 * @param string $houseNumber Posted house number and addition.
	 */
	public function dutch_lookup_without_house_number_rejected(string $houseNumber): void
	{
		$this->_useValidNonce();
		$_GET['houseNumberAndAddition'] = $houseNumber;

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'dutchAddressLookup']);

		self::assertSame(['error' => true, 'message' => 'Missing house number.'], $response);
	}

	/**
	 * Input without a valid leading house number of 1 to 5 digits.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function badHouseNumberProvider(): array
	{
		return [
			'empty'         => [''],
			'leading alpha' => ['A123'],
			'six digits'    => ['123456'],
		];
	}

	/** @test */
	public function validation_without_country_rejected(): void
	{
		$this->_useValidNonce();
		unset($_GET['country']);

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'validate']);

		self::assertSame(['error' => true, 'message' => 'Country not specified.'], $response);
	}

	protected function _useValidNonce(): void
	{
		$_REQUEST['_wpnonce'] = wp_create_nonce(Proxy::NONCE_ACTION);
	}

	/**
	 * Call a proxy endpoint that must end in wp_die() and return the decoded JSON body.
	 *
	 * @param callable $call Proxy endpoint.
	 * @return array
	 */
	protected function _dieResponse(callable $call): array
	{
		try
		{
			$call();
		}
		catch (WPDieException $e)
		{
			return json_decode($e->getMessage(), true);
		}

		self::fail('No WPDieException thrown.');
	}

	protected function _failedCount(): int
	{
		return get_option(self::OPTION_KEY)['apiFailedCount'] ?? 0;
	}

	/**
	 * Mock every request with the given response and record its URL.
	 *
	 * @param int $status HTTP status code to return.
	 * @param string|array $body Raw body, or an array that is JSON encoded.
	 */
	protected function _mockCapturing(int $status, $body): void
	{
		$this->mockApiResponse($status, $body, [], function (string $url): bool {
			$this->_requestedUrls[] = $url;

			return true;
		});
	}
}
