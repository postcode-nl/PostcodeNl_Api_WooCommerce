<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Options;
use WPDieException;

/** Settings page submit: access, nonce, saved fields, account refresh, and local storage cache bust. */
final class OptionsFormTest extends TestCase
{
	private const OLD_ACCOUNT = [
		'apiAccountStatus'    => 'active',
		'apiAccountName'      => 'Old Account',
		'apiAccountLimit'     => '100.00',
		'apiAccountUsage'     => '99.00',
		'apiAccountStartDate' => '2020-01-01',
	];

	protected const SUBMIT_KEY = Options::FORM_NAME_PREFIX . 'submit';
	protected const NONCE_KEY = Options::FORM_NAME_PREFIX . 'nonce';

	/** @var string[] Keys set in $_POST and $_REQUEST, removed in tear_down(). */
	protected $_postedKeys = [];

	public function tear_down(): void
	{
		foreach ($this->_postedKeys as $key)
		{
			unset($_POST[$key], $_REQUEST[$key]);
		}

		$this->_postedKeys = [];
		wp_set_current_user(0);

		parent::tear_down();
	}

	/** @test */
	public function subscriber_sees_not_accessible_and_post_ignored(): void
	{
		$this->_loginAs('subscriber');

		$output = $this->_submit(['displayMode' => 'showAll']);

		self::assertStringContainsString('Not accessible.', $output);
		self::assertSame('default', get_option(self::OPTION_KEY)['displayMode']);
	}

	/** @test */
	public function page_without_submit_saves_nothing_and_skips_account_request(): void
	{
		$this->_loginAs('administrator');
		$requestCount = $this->_mockAccountInfo();
		$rowBefore = get_option(self::OPTION_KEY);

		$this->_show();

		self::assertSame(0, $requestCount->count);
		self::assertSame($rowBefore, get_option(self::OPTION_KEY));
	}

	/** @test */
	public function bad_nonce_dies_before_saving(): void
	{
		$this->_loginAs('administrator');

		try
		{
			$this->_submit(['displayMode' => 'showAll'], 'wrong-nonce');
			self::fail('An invalid nonce did not stop the submit.');
		}
		catch (WPDieException $e)
		{
			self::assertSame('default', get_option(self::OPTION_KEY)['displayMode']);
		}
	}

	/** @test */
	public function submitted_settings_and_country_checkboxes_saved(): void
	{
		$this->_loginAs('administrator');
		$this->_mockAccountInfo();

		$this->_submit([
			'apiKey'                  => 'new-api-key',
			'apiSecret'               => '',
			'displayMode'             => 'showAll',
			'allowAutofillIntlBypass' => 'y',
			'netherlandsMode'         => 'postcodeOnly',
			'allowPoBoxShipping'      => 'n',
			'enableCountryNLD'        => 'on',
		]);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('new-api-key', $row['apiKey']);
		self::assertSame('test-api-secret', $row['apiSecret']);
		self::assertSame('showAll', $row['displayMode']);
		self::assertSame('y', $row['allowAutofillIntlBypass']);
		self::assertSame('postcodeOnly', $row['netherlandsMode']);
		self::assertSame('n', $row['allowPoBoxShipping']);
		self::assertSame(['BEL' => 'BEL'], $row['apiDisabledCountries']);
	}

	/** @test */
	public function unknown_modes_reset_to_default(): void
	{
		$this->_loginAs('administrator');
		$this->_mockAccountInfo();

		$this->_submit(['displayMode' => 'nope', 'netherlandsMode' => 'nope']);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('default', $row['displayMode']);
		self::assertSame('default', $row['netherlandsMode']);
	}

	/** @test */
	public function cleared_key_resets_account_without_request(): void
	{
		$this->_applyOptions(self::OLD_ACCOUNT);
		Main::getInstance()->loadOptions();
		$this->_loginAs('administrator');
		$requests = $this->_mockAccountInfo();

		$this->_submit(['apiKey' => '']);

		self::assertSame(0, $requests->count);
		$this->_assertAccountCleared(get_option(self::OPTION_KEY));
	}

	/**
	 * During an outage the refresh changes nothing, so the row shows what the submit itself kept or cleared.
	 *
	 * @test
	 * @dataProvider credentialsProvider
	 *
	 * @param array<string, string> $credentials Posted key and secret.
	 * @param bool $cleared Whether the old account information is gone.
	 */
	public function old_account_kept_through_outage_only_for_unchanged_credentials(
		array $credentials,
		bool $cleared
	): void
	{
		$this->_applyOptions(self::OLD_ACCOUNT);
		Main::getInstance()->loadOptions();
		$this->_loginAs('administrator');
		$this->mockApiResponse(500, ['error' => 'failure']);

		$this->_submit($credentials);

		$row = get_option(self::OPTION_KEY);
		if ($cleared)
		{
			$this->_assertAccountCleared($row);
		}
		else
		{
			self::assertSame(self::OLD_ACCOUNT, array_intersect_key($row, self::OLD_ACCOUNT));
		}
	}

	/**
	 * Changed and unchanged credentials.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function credentialsProvider(): array
	{
		return [
			'key changed'    => [['apiKey' => 'new-api-key', 'apiSecret' => ''], true],
			'secret changed' => [['apiKey' => 'test-api-key', 'apiSecret' => 'new-secret'], true],
			'unchanged'      => [['apiKey' => 'test-api-key', 'apiSecret' => ''], false],
		];
	}

	/** @test */
	public function refreshed_account_saved_after_submit(): void
	{
		$this->_loginAs('administrator');
		$this->_mockAccountInfo();

		$this->_submit(['apiKey' => 'new-api-key', 'apiSecret' => 'new-secret']);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('active', $row['apiAccountStatus']);
		self::assertSame('Test Account', $row['apiAccountName']);
		self::assertSame('new-secret', $row['apiSecret']);
		self::assertSame('active', Main::getInstance()->getOptions()->getApiStatusDescription());
	}

	/**
	 * @test
	 * @dataProvider poBoxProvider
	 *
	 * @param string $stored Seeded PO-box setting.
	 * @param string $posted Posted PO-box setting.
	 * @param bool $bumped Whether the local storage timestamp, and with it the client token, moves to now.
	 */
	public function stored_addresses_invalidated_only_when_po_boxes_become_denied(
		string $stored,
		string $posted,
		bool $bumped
	): void
	{
		$this->_applyOptions(['allowPoBoxShipping' => $stored, 'localStorageTimestamp' => 1000]);
		Main::getInstance()->loadOptions();
		$this->_loginAs('administrator');
		$this->_mockAccountInfo();

		$this->_submit(['allowPoBoxShipping' => $posted]);

		$timestamp = get_option(self::OPTION_KEY)['localStorageTimestamp'];
		if ($bumped)
		{
			self::assertEqualsWithDelta(time(), $timestamp, 5);
		}
		else
		{
			self::assertSame(1000, $timestamp);
		}
	}

	/**
	 * PO-box transitions.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function poBoxProvider(): array
	{
		return [
			'allow to deny'   => ['y', 'n', true],
			'deny to allow'   => ['n', 'y', false],
			'deny stays deny' => ['n', 'n', false],
		];
	}

	/**
	 * @param array<string, mixed> $row Saved option row.
	 */
	protected function _assertAccountCleared(array $row): void
	{
		self::assertSame('new', $row['apiAccountStatus']);
		foreach (['apiAccountName', 'apiAccountLimit', 'apiAccountUsage', 'apiAccountStartDate'] as $key)
		{
			self::assertNull($row[$key], $key);
		}
	}

	protected function _loginAs(string $role): void
	{
		wp_set_current_user(self::factory()->user->create(['role' => $role]));
	}

	/**
	 * Posts the settings form for the current user and renders the page.
	 *
	 * @param array<string, string> $fields Field names without the form prefix.
	 * @param string|null $nonce Nonce to post, a valid one for the current user when null.
	 * @return string Page output.
	 */
	protected function _submit(array $fields, ?string $nonce = null): string
	{
		$posted = [
			self::SUBMIT_KEY => 'Save changes',
			self::NONCE_KEY  => $nonce ?? wp_create_nonce(self::SUBMIT_KEY),
		];
		foreach ($fields as $name => $value)
		{
			$posted[Options::FORM_NAME_PREFIX . $name] = $value;
		}

		foreach ($posted as $key => $value)
		{
			$_POST[$key] = $value;
			$_REQUEST[$key] = $value;
			$this->_postedKeys[] = $key;
		}

		return $this->_show();
	}

	protected function _show(): string
	{
		ob_start();
		try
		{
			Main::getInstance()->getOptions()->show();
		}
		finally
		{
			$output = ob_get_clean();
		}

		return $output;
	}

	/**
	 * Mocks a successful account info response.
	 *
	 * @param callable|null $onRequest Called when the account request goes out.
	 * @return \stdClass Holds the number of account requests in `count`.
	 */
	protected function _mockAccountInfo(?callable $onRequest = null): \stdClass
	{
		$requests = (object) ['count' => 0];
		$this->mockApiResponse(
			200,
			[
				'hasAccess'    => true,
				'name'         => 'Test Account',
				'subscription' => ['limit' => '250.00', 'usage' => '12.34', 'startDate' => '2024-02-01'],
			],
			[],
			static function (string $url) use ($requests, $onRequest): bool {
				if (strpos($url, 'account/v1/info') === false)
				{
					return false;
				}

				$requests->count++;
				if ($onRequest !== null)
				{
					$onRequest();
				}

				return true;
			}
		);

		return $requests;
	}
}
