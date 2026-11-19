<?php

namespace PostcodeNl\Tests\Integration;

use PostcodeNl\AddressAutocomplete\Main;
use PostcodeNl\AddressAutocomplete\Options;
use WPDieException;

/** Settings page submit: access, nonce, saved fields, account refresh, and local storage cache bust. */
final class OptionsFormTest extends TestCase
{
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
	public function unknown_display_mode_reset_while_unknown_dutch_mode_kept(): void
	{
		$this->_loginAs('administrator');
		$this->_mockAccountInfo();

		$this->_submit(['displayMode' => 'nope', 'netherlandsMode' => 'nope']);

		$row = get_option(self::OPTION_KEY);
		self::assertSame('default', $row['displayMode']);
		// Source issue 2: the Dutch-mode allow-list never runs, so the value is stored. Expect 'default' once fixed.
		self::assertSame('nope', $row['netherlandsMode']);
	}

	/**
	 * New credentials invalidate the stored account status and name; the submit saves that reset before the account
	 * refresh, so the row is inspected at the moment the refresh request goes out. Unchanged credentials keep both.
	 *
	 * @test
	 * @dataProvider credentialsProvider
	 *
	 * @param array<string, string> $credentials Posted key and secret.
	 * @param string $expectedSecret Stored secret after the submit.
	 * @param string $statusAtRefresh Account status stored when the account request goes out.
	 * @param string|null $nameAtRefresh Account name stored when the account request goes out.
	 */
	public function account_reset_before_refresh_only_for_changed_credentials(
		array $credentials,
		string $expectedSecret,
		string $statusAtRefresh,
		?string $nameAtRefresh
	): void
	{
		$this->_applyOptions(['apiAccountName' => 'Old Account']);
		Main::getInstance()->loadOptions();
		$this->_loginAs('administrator');

		$rowAtRefresh = null;
		$this->_mockAccountInfo(static function () use (&$rowAtRefresh): void {
			$rowAtRefresh = get_option(self::OPTION_KEY);
		});

		$this->_submit($credentials);

		self::assertSame($statusAtRefresh, $rowAtRefresh['apiAccountStatus']);
		self::assertSame($nameAtRefresh, $rowAtRefresh['apiAccountName']);
		self::assertSame($expectedSecret, get_option(self::OPTION_KEY)['apiSecret']);
	}

	/**
	 * Changed and unchanged credentials.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function credentialsProvider(): array
	{
		return [
			'key changed'    => [['apiKey' => 'new-api-key', 'apiSecret' => ''], 'test-api-secret', 'new', null],
			'secret changed' => [['apiKey' => 'test-api-key', 'apiSecret' => 'new-secret'], 'new-secret', 'new', null],
			'unchanged'      => [
				['apiKey' => 'test-api-key', 'apiSecret' => ''],
				'test-api-secret',
				'active',
				'Old Account',
			],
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

		// Source issue 5: the refresh is saved from the pre-reload object, so Main still holds the pre-refresh status.
		self::assertSame('new', Main::getInstance()->getOptions()->getApiStatusDescription());

		Main::getInstance()->loadOptions();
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
