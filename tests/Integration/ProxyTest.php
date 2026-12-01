<?php

namespace PostcodeNl\Tests\Integration;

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

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), $method], 403);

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
	public function missing_session_header_rejected_without_request(string $method): void
	{
		$this->_useValidNonce();
		$this->_mockCapturing(200, []);

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), $method], 400);

		self::assertTrue($response['error']);
		self::assertStringContainsString('X-Autocomplete-Session', $response['message']);
		self::assertSame([], $this->_requestedUrls);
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

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'autocomplete'], 400);

		self::assertTrue($response['error']);
		self::assertStringContainsString('Session value `bad` does not conform', $response['message']);
		self::assertSame([], $this->_requestedUrls);
		self::assertSame(0, $this->_failedCount());
	}

	/**
	 * @test
	 * @dataProvider apiFailureProvider
	 *
	 * @param int|null $apiStatus HTTP status returned by the API, or null for a transport error.
	 * @param string $body Raw API response body.
	 * @param int $responseStatus HTTP status the proxy answers with; the frontend falls back to manual entry on 503
	 *   and shows an error message on other failures.
	 * @param int $failedCount Expected apiFailedCount in the option row.
	 */
	public function api_failure_answered_with_json_error(
		?int $apiStatus,
		string $body,
		int $responseStatus,
		int $failedCount
	): void
	{
		$this->_useValidNonce();
		$_SERVER[self::SESSION_SERVER_KEY] = 'session-1234';
		if ($apiStatus === null)
		{
			$this->mockTransportError();
		}
		else
		{
			$this->mockApiResponse($apiStatus, $body);
		}

		try
		{
			Main::getInstance()->getProxy()->autocomplete();
			self::fail('No WPDieException thrown.');
		}
		catch (WPDieException $e)
		{
			self::assertTrue(json_decode($e->getMessage(), true)['error']);
			self::assertSame($responseStatus, $e->getCode());
		}

		self::assertSame($failedCount, $this->_failedCount());
	}

	/**
	 * API failures with the proxy's response status and whether the API is marked down.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function apiFailureProvider(): array
	{
		return [
			'400'             => [400, '{}', 400, 0],
			'401'             => [401, '{}', 502, 0],
			'403'             => [403, '{}', 403, 0],
			'404'             => [404, '{}', 502, 0],
			'418'             => [418, '{}', 502, 0],
			'429'             => [429, '{}', 502, 0],
			'invalid JSON'    => [200, 'not json', 502, 0],
			'500'             => [500, '{}', 503, 1],
			'503'             => [503, '{}', 503, 1],
			'transport error' => [null, '', 503, 1],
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

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'dutchAddressLookup'], 400);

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

		$response = $this->_dieResponse([Main::getInstance()->getProxy(), 'validate'], 400);

		self::assertSame(['error' => true, 'message' => 'Country not specified.'], $response);
	}

	protected function _useValidNonce(): void
	{
		$_REQUEST['_wpnonce'] = wp_create_nonce(Proxy::NONCE_ACTION);
	}

	/**
	 * Call a proxy endpoint that must end in wp_die() with the given HTTP status and return the decoded JSON body.
	 *
	 * @param callable $call Proxy endpoint.
	 * @param int $status Expected HTTP status; anything but 2xx makes the frontend take its error path.
	 * @return array
	 */
	protected function _dieResponse(callable $call, int $status): array
	{
		try
		{
			$call();
		}
		catch (WPDieException $e)
		{
			self::assertSame($status, $e->getCode());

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
