<?php

namespace PostcodeNl\Tests\Integration;

use DateTime;
use PostcodeNl\AddressAutocomplete\Exception\ClientException;
use PostcodeNl\AddressAutocomplete\Exception\Exception;
use PostcodeNl\AddressAutocomplete\Main;

/** Account status, country cache, and API-down backoff. */
final class OptionsTest extends TestCase
{
	/** @test */
	public function defaults_returned_for_empty_option_row(): void
	{
		delete_option(self::OPTION_KEY);
		Main::getInstance()->loadOptions();

		$options = Main::getInstance()->getOptions();

		self::assertSame('', $options->apiKey);
		self::assertSame('', $options->apiSecret);
		self::assertFalse($options->isApiActive());
		self::assertSame('default', $options->netherlandsMode);
		self::assertSame('default', $options->displayMode);
		self::assertSame('n', $options->allowAutofillIntlBypass);
		self::assertSame('y', $options->allowPoBoxShipping);
	}

	/**
	 * @test
	 * @dataProvider keyAndSecretProvider
	 *
	 * @param array<string, string> $overrides Credentials to seed.
	 * @param bool $expected Whether both credentials are present.
	 */
	public function has_key_and_secret_requires_both_non_empty(array $overrides, bool $expected): void
	{
		$this->_applyOptions($overrides);
		Main::getInstance()->loadOptions();

		self::assertSame($expected, Main::getInstance()->getOptions()->hasKeyAndSecret());
	}

	/**
	 * Credential combinations, including empty values.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function keyAndSecretProvider(): array
	{
		return [
			'both set'     => [[], true],
			'empty key'    => [['apiKey' => ''], false],
			'empty secret' => [['apiSecret' => ''], false],
		];
	}

	/**
	 * @test
	 * @dataProvider accountStatusProvider
	 *
	 * @param string $status Seeded account status.
	 * @param bool $expected Expected activity.
	 */
	public function api_active_only_for_active_status(string $status, bool $expected): void
	{
		$this->_applyOptions(['apiAccountStatus' => $status]);
		Main::getInstance()->loadOptions();

		self::assertSame($expected, Main::getInstance()->getOptions()->isApiActive());
	}

	/**
	 * Every account status the plugin recognises.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function accountStatusProvider(): array
	{
		return [
			'new'                 => ['new', false],
			'invalid credentials' => ['invalidCredentials', false],
			'inactive'            => ['inactive', false],
			'active'              => ['active', true],
		];
	}

	/**
	 * @test
	 * @dataProvider statusTextProvider
	 *
	 * @param string $status Seeded account status.
	 * @param string $description Expected status description.
	 * @param string $hint Expected status hint.
	 */
	public function status_text_matches_account_status(string $status, string $description, string $hint): void
	{
		$this->_applyOptions(['apiAccountStatus' => $status]);
		Main::getInstance()->loadOptions();

		self::assertSame($description, Main::getInstance()->getOptions()->getApiStatusDescription());
		self::assertSame($hint, Main::getInstance()->getOptions()->getApiStatusHint());
	}

	/**
	 * Description and hint for each known account status.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function statusTextProvider(): array
	{
		return [
			'new' => [
				'new',
				'new',
				'Add your Postcode.eu API subscription key and secret.',
			],
			'active' => [
				'active',
				'active',
				'The Postcode.eu API is successfully connected.',
			],
			'invalid credentials' => [
				'invalidCredentials',
				'invalid key and/or secret',
				'Make sure you used the correct Postcode.eu API subscription key and secret.',
			],
			'inactive' => [
				'inactive',
				'inactive',
				'Your Postcode.eu API subscription is currently inactive, please login to your account'
					. ' and follow the steps to activate your account.',
			],
		];
	}

	/** @test */
	public function unknown_status_throws_for_status_text(): void
	{
		$this->_applyOptions(['apiAccountStatus' => 'bogus']);
		Main::getInstance()->loadOptions();
		$options = Main::getInstance()->getOptions();

		foreach (['getApiStatusDescription', 'getApiStatusHint'] as $method)
		{
			try
			{
				$options->$method();
				self::fail($method . '() did not throw for an unknown status.');
			}
			catch (Exception $e)
			{
				self::assertSame('Invalid account status value.', $e->getMessage());
			}
		}
	}

	/** @test */
	public function legacy_postcode_only_flag_forces_default_mode(): void
	{
		$this->_applyOptions(['netherlandsMode' => 'postcodeOnly', 'netherlandsPostcodeOnly' => true]);
		Main::getInstance()->loadOptions();

		// Source issue 1: the legacy conversion looks inverted. Expect 'postcodeOnly' here once fixed.
		self::assertSame('default', Main::getInstance()->getOptions()->netherlandsMode);

		$this->_applyOptions(['netherlandsMode' => 'postcodeOnly']);
		Main::getInstance()->loadOptions();

		self::assertSame('postcodeOnly', Main::getInstance()->getOptions()->netherlandsMode);
	}

	/** @test */
	public function api_down_failure_persisted(): void
	{
		Main::getInstance()->registerApiDown();

		$row = get_option(self::OPTION_KEY);

		self::assertSame(1, $row['apiFailedCount']);
		self::assertEqualsWithDelta(time(), (new DateTime($row['apiFailedDateTime']))->getTimestamp(), 5);

		// Source issue 9: only the init closure flips the in-process flag, so this object still looks active.
		self::assertTrue(Main::getInstance()->getOptions()->isApiActive());
	}

	/** @test */
	public function fresh_country_cache_used_without_http(): void
	{
		[$countries, $requestCount] = $this->_countHttpRequests(
			static fn(): array => Main::getInstance()->getOptions()->getSupportedCountries()
		);

		self::assertSame(0, $requestCount);
		self::assertSame(
			[
				['iso2' => 'NL', 'iso3' => 'NLD', 'name' => 'Netherlands'],
				['iso2' => 'BE', 'iso3' => 'BEL', 'name' => 'Belgium'],
			],
			$countries
		);
	}

	/**
	 * @test
	 * @dataProvider staleCountryCacheProvider
	 *
	 * @param string $accountInfoDateTime Seeded cache timestamp, empty when never retrieved.
	 */
	public function stale_country_cache_refreshed_from_api(string $accountInfoDateTime): void
	{
		$this->_applyOptions(['apiAccountInfoDateTime' => $accountInfoDateTime]);
		Main::getInstance()->loadOptions();

		$countries = [
			['iso2' => 'DE', 'iso3' => 'DEU', 'name' => 'Germany'],
			['iso2' => 'FR', 'iso3' => 'FRA', 'name' => 'France'],
		];
		$requestedUrls = [];
		$this->mockApiResponse(200, $countries, [], static function (string $url) use (&$requestedUrls): bool {
			$requestedUrls[] = $url;
			return true;
		});

		$result = Main::getInstance()->getOptions()->getSupportedCountries();

		self::assertSame($countries, $result);
		self::assertCount(1, $requestedUrls);
		self::assertStringContainsString('international/v1/supported-countries', $requestedUrls[0]);

		$row = get_option(self::OPTION_KEY);
		self::assertSame($countries, json_decode($row['supportedCountries'], true));
		self::assertEqualsWithDelta(time(), (new DateTime($row['apiAccountInfoDateTime']))->getTimestamp(), 5);
	}

	/**
	 * Cache timestamps that force a refresh.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function staleCountryCacheProvider(): array
	{
		return [
			'older than one day' => [(new DateTime('-2 days'))->format('Y-m-d H:i:s')],
			'never retrieved'    => [''],
		];
	}

	/** @test */
	public function refresh_failure_keeps_previous_country_list(): void
	{
		$this->_applyOptions([
			'apiAccountInfoDateTime' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
		]);
		Main::getInstance()->loadOptions();

		$this->mockApiResponse(400, ['error' => 'bad request']);

		$countries = Main::getInstance()->getOptions()->getSupportedCountries();

		self::assertSame(['NL', 'BE'], array_column($countries, 'iso2'));
	}

	/** @test */
	public function refresh_failure_without_previous_list_throws(): void
	{
		$this->_applyOptions([
			'apiAccountInfoDateTime' => (new DateTime('-2 days'))->format('Y-m-d H:i:s'),
			'supportedCountries'     => 'null',
		]);
		Main::getInstance()->loadOptions();

		$this->mockApiResponse(400, ['error' => 'bad request']);

		$this->expectException(ClientException::class);

		Main::getInstance()->getOptions()->getSupportedCountries();
	}

	/**
	 * @test
	 * @dataProvider noFailureStateProvider
	 *
	 * @param array<string, mixed> $overrides Failure state to seed.
	 */
	public function api_down_check_false_without_failure_state(array $overrides): void
	{
		$this->_applyOptions($overrides);
		Main::getInstance()->loadOptions();

		[$result, $requestCount] = $this->_countHttpRequests(
			static fn(): bool => Main::getInstance()->getOptions()->checkApiDown()
		);

		self::assertFalse($result);
		self::assertSame(0, $requestCount);
	}

	/**
	 * Failure states that are incomplete enough to skip the account check.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function noFailureStateProvider(): array
	{
		return [
			'never failed'             => [[]],
			'count without timestamp'  => [['apiFailedCount' => 3]],
			'timestamp without count'  => [['apiFailedDateTime' => '2024-01-01 00:00:00']],
		];
	}

	/** @test */
	public function api_down_check_skipped_inside_retry_window(): void
	{
		$this->_applyOptions([
			'apiFailedDateTime' => (new DateTime('-10 seconds'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 1,
		]);
		Main::getInstance()->loadOptions();

		[$result, $requestCount] = $this->_countHttpRequests(
			static fn(): bool => Main::getInstance()->getOptions()->checkApiDown()
		);

		self::assertTrue($result);
		self::assertSame(0, $requestCount);
	}

	/** @test */
	public function expired_retry_window_restores_active_account(): void
	{
		$this->_applyOptions([
			'apiFailedDateTime' => (new DateTime('-31 seconds'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 1,
		]);
		Main::getInstance()->loadOptions();

		$requestedUrls = [];
		$this->mockApiResponse(
			200,
			[
				'hasAccess'    => true,
				'name'         => 'Test Account',
				'subscription' => [
					'limit'     => '250.00',
					'usage'     => '12.34',
					'startDate' => '2024-02-01',
				],
			],
			[],
			static function (string $url) use (&$requestedUrls): bool {
				$requestedUrls[] = $url;

				return true;
			}
		);

		$result = Main::getInstance()->getOptions()->checkApiDown();

		self::assertFalse($result);
		self::assertCount(1, $requestedUrls);
		self::assertStringContainsString('account/v1/info', $requestedUrls[0]);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('active', $row['apiAccountStatus']);
		self::assertSame('Test Account', $row['apiAccountName']);
		self::assertSame('250.00', $row['apiAccountLimit']);
		self::assertSame('12.34', $row['apiAccountUsage']);
		self::assertSame('2024-02-01', $row['apiAccountStartDate']);
		self::assertSame(0, $row['apiFailedCount']);
		self::assertSame('', $row['apiFailedDateTime']);

		Main::getInstance()->loadOptions();
		self::assertSame('active', Main::getInstance()->getOptions()->getApiStatusDescription());
	}

	/** @test */
	public function expired_retry_window_marks_account_inactive_without_access(): void
	{
		$this->_applyOptions([
			'apiFailedDateTime' => (new DateTime('-31 seconds'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 1,
		]);
		Main::getInstance()->loadOptions();

		$this->mockApiResponse(200, ['hasAccess' => false, 'name' => 'Suspended Account']);

		$result = Main::getInstance()->getOptions()->checkApiDown();

		// Any 200 clears the failure state, so the API no longer counts as down even though access is gone.
		self::assertFalse($result);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('inactive', $row['apiAccountStatus']);
		self::assertSame('Suspended Account', $row['apiAccountName']);
		self::assertSame(0, $row['apiFailedCount']);
		self::assertSame('', $row['apiFailedDateTime']);
	}

	/** @test */
	public function expired_retry_window_marks_invalid_credentials(): void
	{
		$this->_applyOptions([
			'apiAccountName'    => 'Stale Account',
			'apiFailedDateTime' => (new DateTime('-31 seconds'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 1,
		]);
		Main::getInstance()->loadOptions();

		$this->mockApiResponse(401, ['error' => 'unauthorized']);

		Main::getInstance()->getOptions()->checkApiDown();

		$row = get_option(self::OPTION_KEY);
		self::assertSame('invalidCredentials', $row['apiAccountStatus']);
		self::assertNull($row['apiAccountName']);
		self::assertSame(0, $row['apiFailedCount']);
		self::assertSame('', $row['apiFailedDateTime']);
	}

	/** @test */
	public function expired_retry_window_records_server_failure(): void
	{
		$this->_applyOptions([
			'apiFailedDateTime' => (new DateTime('-31 seconds'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 1,
		]);
		Main::getInstance()->loadOptions();

		$this->mockApiResponse(503, ['error' => 'unavailable']);

		$result = $this->_callWithSuppressedArrayToStringWarning(
			static fn(): bool => Main::getInstance()->getOptions()->checkApiDown()
		);

		self::assertTrue($result);

		$row = get_option(self::OPTION_KEY);
		// Source issue 10: an outage resets the account status to 'new'.
		self::assertSame('new', $row['apiAccountStatus']);
		self::assertSame(2, $row['apiFailedCount']);
		self::assertEqualsWithDelta(time(), (new DateTime($row['apiFailedDateTime']))->getTimestamp(), 5);
	}

	/** @test */
	public function retry_interval_past_interval_list_throws(): void
	{
		$this->_applyOptions([
			'apiFailedDateTime' => (new DateTime('-14 minutes'))->format('Y-m-d H:i:s'),
			'apiFailedCount'    => 7,
		]);
		Main::getInstance()->loadOptions();

		// Source issue 7: Options.php:942 passes a class constant to end(), which requires a variable.
		$this->expectException(\Error::class);
		$this->expectExceptionMessageMatches('/passed by reference/');

		Main::getInstance()->getOptions()->checkApiDown();
	}

	/**
	 * Runs $callback while measuring outbound HTTP, failing on a request instead of letting it hit the network.
	 *
	 * @param callable $callback Returns the value under test.
	 * @return array{0: mixed, 1: int} The callback result and the number of requests made.
	 */
	protected function _countHttpRequests(callable $callback): array
	{
		$requestCount = 0;
		$interceptor = static function ($preempt, array $args, string $url) use (&$requestCount) {
			$requestCount++;

			return new \WP_Error('unexpected_http_request', $url);
		};

		add_filter('pre_http_request', $interceptor, -20, 3);

		try
		{
			$result = $callback();
		}
		finally
		{
			remove_filter('pre_http_request', $interceptor, -20);
		}

		return [$result, $requestCount];
	}
}
