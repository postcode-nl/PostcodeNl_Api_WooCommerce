<?php

namespace PostcodeNl\AddressAutocomplete;

use DateTime;
use PostcodeNl\AddressAutocomplete\Exception\AuthenticationException;
use PostcodeNl\AddressAutocomplete\Exception\ClientException;
use PostcodeNl\AddressAutocomplete\Exception\Exception;
use PostcodeNl\AddressAutocomplete\Exception\ForbiddenException;
use PostcodeNl\AddressAutocomplete\Exception\RemoteRequestException;
use PostcodeNl\AddressAutocomplete\Exception\ServerUnavailableException;
use PostcodeNl\AddressAutocomplete\Exception\UnexpectedException;
use function get_option;
use function update_option;

defined('ABSPATH') || exit;

class Options
{
	public const FORM_NAME_PREFIX = 'postcodenl_address_autocomplete_';
	public const MENU_SLUG = 'postcode-eu-address-validation';

	protected const OPTION_KEY = '_postcodenl_address_autocomplete_options';
	protected const REQUIRED_USER_CAPABILITY = 'activate_plugins';

	protected const API_ACCOUNT_STATUS_NEW = 'new';
	protected const API_ACCOUNT_STATUS_INVALID_CREDENTIALS = 'invalidCredentials';
	protected const API_ACCOUNT_STATUS_INACTIVE = 'inactive';
	protected const API_ACCOUNT_STATUS_ACTIVE = 'active';

	protected const NETHERLANDS_MODE_DEFAULT = 'default';
	protected const NETHERLANDS_MODE_POSTCODE_ONLY = 'postcodeOnly';

	protected const DISPLAY_MODE_DEFAULT = 'default';
	protected const DISPLAY_MODE_SHOW_ON_ADDRESS = 'showOnAddress';
	protected const DISPLAY_MODE_SHOW_ALL = 'showAll';

	protected const FORM_ACTION_NAME = self::FORM_NAME_PREFIX . 'submit';
	protected const FORM_ACTION_NONCE_NAME = self::FORM_NAME_PREFIX . 'nonce';
	protected const FORM_PER_COUNTRY_NAME = 'enableCountry';

	protected const SUPPORTED_COUNTRY_LIST_EXPIRATION = '-1 day';

	/** @var string Version of locally stored data. Change it to force client-side update. */
	protected const LOCAL_STORAGE_VERSION = '2';

	protected const API_RETRY_INTERVALS = [
		'+30 seconds', '+1 minute', '+2 minutes', '+5 minutes', '+10 minutes', '+15 minutes',
	];


	public $apiKey = '';
	public $apiSecret = '';
	/**
	 * @var string With what kind of validation Dutch addresses should be validated,
 	 *      the options are the international API or legacy postcode and house number validation.
	 */
	public $displayMode = self::DISPLAY_MODE_DEFAULT;

	/** @var string The mode used for Dutch address validation.  */
	public $netherlandsMode;

	/** @var string Add manual entry link to skip autocomplete. */
	public $allowAutofillIntlBypass;

	/** @var string Allow shipping to PO boxes. */
	public $allowPoBoxShipping;

	/** @var array */
	protected $_supportedCountries;
	/** @var \DateTime|null The most recent date time Api account information was imported. */
	protected $_apiAccountInfoDateTime;
	/** @var string The status of the account since the last time the credentials changed */
	protected $_apiAccountStatus;
	/** @var string|null The Postcode.eu API account name associated with the configured credentials, or null if it has not been retrieved yet. */
	protected $_apiAccountName;
	/** @var string|null The Postcode.eu API account limit. */
	protected $_apiAccountLimit;
	/** @var string|null The Postcode.eu API account usage of the current subscription period. */
	protected $_apiAccountUsage;
	/** @var string|null The Postcode.eu API account subscription start period. */
	protected $_apiAccountStartDate;
	/** @var array List of country codes for which the autocomplete API is disabled, even though it is supported. */
	protected $_apiDisabledCountries;

	/** @var int|null Local storage timestamp, used for local storage token. */
	protected $_localStorageTimestamp;

	/** @var \DateTime|null Last failed Api response. null if never. */
	protected $_apiFailedDateTime;
	/** @var int The number of times the Api did not respond properly. */
	protected $_apiFailedCount;

	protected $_isApiDown = false;


	public function __construct()
	{
		$data = get_option(static::OPTION_KEY, []);
		$this->apiKey = $data['apiKey'] ?? '';
		$this->apiSecret = $data['apiSecret'] ?? '';
		$this->netherlandsMode = $data['netherlandsMode'] ?? static::NETHERLANDS_MODE_DEFAULT;
		$this->displayMode = $data['displayMode'] ?? static::DISPLAY_MODE_DEFAULT;
		$this->allowAutofillIntlBypass = $data['allowAutofillIntlBypass'] ?? 'n';
		$this->_supportedCountries = json_decode($data['supportedCountries'] ?? 'NULL', true);
		$apiAccountInfoDateTime = $data['apiAccountInfoDateTime'] ?? '';
		$this->_apiAccountInfoDateTime = $apiAccountInfoDateTime === '' ? null : new DateTime($apiAccountInfoDateTime);
		$this->_apiAccountStatus = $data['apiAccountStatus'] ?? static::API_ACCOUNT_STATUS_NEW;
		$this->_apiAccountName = $data['apiAccountName'] ?? null;
		$this->_apiAccountLimit = $data['apiAccountLimit'] ?? null;
		$this->_apiAccountUsage = $data['apiAccountUsage'] ?? null;
		$this->_apiAccountStartDate = $data['apiAccountStartDate'] ?? null;
		$this->_apiDisabledCountries = $data['apiDisabledCountries'] ?? [];
		$this->allowPoBoxShipping = $data['allowPoBoxShipping'] ?? 'y';
		$this->_localStorageTimestamp = $data['localStorageTimestamp'] ?? 0;
		$apiFailedDateTime = $data['apiFailedDateTime'] ?? '';
		$this->_apiFailedDateTime = $apiFailedDateTime === '' ? null : new DateTime($apiFailedDateTime);
		$this->_apiFailedCount = $data['apiFailedCount'] ?? 0;

		add_action('init', function () { $this->_isApiDown = $this->checkApiDown(); });
	}

	public function show(): void
	{
		if (!current_user_can(static::REQUIRED_USER_CAPABILITY))
		{
			esc_html_e('Not accessible.', 'postcode-eu-address-validation');
			return;
		}

		if (
			isset($_POST[static::FORM_ACTION_NAME], $_POST[static::FORM_ACTION_NONCE_NAME])
			&& false !== check_admin_referer(static::FORM_ACTION_NAME, static::FORM_ACTION_NONCE_NAME)
		)
		{
			$this->_handleSubmit();
		}

		$markup = '<div class="wrap postcode-eu">';
		$markup .= sprintf(
			'<h2>%s</h2>',
			/* translators: %s is the plugin name. */
			sprintf(esc_html__('%s settings', 'postcode-eu-address-validation'), Main::NAME)
		);
		$markup .= '<form method="post" action="">';
		$markup .= wp_nonce_field(static::FORM_ACTION_NAME, static::FORM_ACTION_NONCE_NAME, true, false);

		$markup .= '<table class="form-table">';

		$markup .= $this->_getInputRow(
			esc_html__('API key', 'postcode-eu-address-validation'),
			'apiKey',
			$this->apiKey,
			'text',
			esc_html__(
				'The API key is provided by Postcode.eu after completing account registration. You can also request new credentials if you lost them.',
				'postcode-eu-address-validation'
			)
			. '<br/>' .
			sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url(__('https://account.postcode.eu/', 'postcode-eu-address-validation')),
				esc_html__('Log into your Postcode.eu account', 'postcode-eu-address-validation')
			)
			. '<br/>' .
			sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url(__('https://www.postcode.eu/products/address-api/prices', 'postcode-eu-address-validation')),
				esc_html__('Register a new Postcode.eu account', 'postcode-eu-address-validation')
			)
		);
		$markup .= $this->_getInputRow(
			esc_html__('API secret', 'postcode-eu-address-validation'),
			'apiSecret',
			'',
			'password',
			esc_html__('Your API secret as provided by Postcode.eu.', 'postcode-eu-address-validation')
		);
		$markup .= $this->_getInputRow(
			esc_html__('Address field display mode', 'postcode-eu-address-validation'),
			'displayMode',
			$this->displayMode,
			'select',
			esc_html__('How to display the address fields in the checkout form.', 'postcode-eu-address-validation'),
			$this->getDisplayModeDescriptions()
		);
		$markup .= $this->_getInputRow(
			esc_html__('Add manual entry link', 'postcode-eu-address-validation'),
			'allowAutofillIntlBypass',
			$this->allowAutofillIntlBypass,
			'select',
			esc_html__('Allows users to skip the autocomplete field and manually enter an address. Enabling this option may lead to invalid addresses. Applies only to the full lookup method.', 'postcode-eu-address-validation'),
			['n' => esc_html__('No'), 'y' => esc_html__('Yes')]
		);
		$markup .= $this->_getInputRow(
			esc_html__('Dutch address lookup method', 'postcode-eu-address-validation'),
			'netherlandsMode',
			$this->netherlandsMode,
			'select',
			esc_html__(
				'Which method to use for Dutch address lookups. "Full lookup" allows searching through city and street names, the "Postcode and house number only" method only supports exact postcode and house number lookups but costs less per address.',
				'postcode-eu-address-validation'
			)
			. '<br/>' .
			sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url(__('https://www.postcode.eu/products/address-api/prices', 'postcode-eu-address-validation')),
				esc_html__('Product pricing', 'postcode-eu-address-validation')
			),
			$this->getNetherlandsModeDescriptions(),
		);
		$markup .= $this->_getInputRow(
			esc_html__('PO box shipping', 'postcode-eu-address-validation'),
			'allowPoBoxShipping',
			$this->allowPoBoxShipping,
			'select',
			esc_html__('Allow or deny shipping to post office boxes.', 'postcode-eu-address-validation'),
			['y' => esc_html__('Allow', 'postcode-eu-address-validation'), 'n' => esc_html__('Deny', 'postcode-eu-address-validation')]
		);

		if ($this->hasKeyAndSecret())
		{
			$countryListItems = [];
			foreach ($this->getSupportedCountries() as $supportedCountry)
			{
				$checkbox = sprintf(
					'<input type="checkbox" name="%s" %s/>',
					static::FORM_NAME_PREFIX . static::FORM_PER_COUNTRY_NAME . $supportedCountry['iso3'],
					isset($this->_apiDisabledCountries[$supportedCountry['iso3']]) ? '' : 'checked'
				);

				$countryName = $this->_getCountryName($supportedCountry);
				$countryListItems[$countryName] = sprintf(
					'<li><label>%s %s</label></li>',
					$checkbox,
					$countryName
				);
			}

			ksort($countryListItems);

			$markup .= sprintf(
				'<tr><th>%s</th><td><ul class="postcode-eu-enabled-countries">%s</ul></td></tr>',
				esc_html__('Enabled countries', 'postcode-eu-address-validation'),
				implode($countryListItems)
			);
		}

		$markup .= '</table>';
		$markup .= vsprintf(
			'<p class="submit"><input type="submit" name="%s" id="submit" class="button button-primary" value="%s"></p>',
			[static::FORM_ACTION_NAME, esc_html__('Save changes', 'postcode-eu-address-validation')]
		);

		$markup .= '<hr>';
		$markup .= $this->_getApiStatusMarkup();

		$markup .= '<hr>';
		$markup .= $this->_getDebugInfoMarkup();

		$markup .= '</form>';
		$markup .= '</div>';

		print($markup);
	}

	private function _getApiStatusMarkup(): string
	{
		$markup = sprintf('<h3>%s</h3>', esc_html__('API connection', 'postcode-eu-address-validation'));
		$markup .= sprintf(
			'<dl><dt>%s</dt><dd><span class="api-status api-status-%s">%s</span> - <a href="%s" target="_blank" rel="noopener">%s</a></dd>',
			esc_html__('API status', 'postcode-eu-address-validation'),
			$this->_apiFailedDateTime === null ? 'up' : 'down',
			$this->_apiFailedDateTime === null
				? esc_html__('Up', 'postcode-eu-address-validation')
				: esc_html__('Down', 'postcode-eu-address-validation'),
			esc_url(__('https://status.postcode.eu/', 'postcode-eu-address-validation')),
			esc_html__('View API status page', 'postcode-eu-address-validation')
		);

		$markup .= sprintf(
			'<dl><dt>%s</dt><dd><span class="subscription-status subscription-status-%s">%s</span> - %s</dd>',
			esc_html__('Subscription status', 'postcode-eu-address-validation'),
			$this->_apiAccountStatus,
			ucfirst($this->getApiStatusDescription()),
			$this->getApiStatusHint()
		);
		$markup .= sprintf(
			'<dl><dt>%s</dt><dd><span class="subscription-status-date">%s</span></dd>',
			esc_html__('Subscription status retrieved', 'postcode-eu-address-validation'),
			$this->_apiAccountInfoDateTime === null
				? esc_html__('Never', 'postcode-eu-address-validation')
				: wp_date(get_option('date_format') . ' ' . get_option('time_format'), $this->_apiAccountInfoDateTime->getTimestamp())
		);

		if ($this->_apiAccountName !== null)
		{
			$markup .= sprintf(
				'<dt>%s</dt><dd>%s</dd>',
				esc_html__('API account name', 'postcode-eu-address-validation'), $this->_apiAccountName
			);
		}

		if ($this->_apiAccountStartDate !== null)
		{
			$markup .= sprintf(
				'<dt>%s</dt><dd>%s</dd>',
				esc_html__('API subscription start date', 'postcode-eu-address-validation'),
				wp_date(get_option('date_format'), (new DateTime($this->_apiAccountStartDate))->getTimestamp())
			);
		}

		if ($this->_apiAccountLimit !== null && $this->_apiAccountUsage !== null)
		{
			$markup .= sprintf(
				'<dt>%s</dt><dd>%s / %s %s</dd>',
				esc_html__('API subscription usage', 'postcode-eu-address-validation'),
				$this->_apiAccountUsage,
				$this->_apiAccountLimit,
				esc_html__('euro', 'postcode-eu-address-validation')
			);
		}

		$markup .= '</dl>';

		return '<div class="postcode-eu-api-status">' . $markup . '</div>';
	}

	private function _getDebugInfoMarkup(): string
	{
		$head = sprintf('<h3>%s</h3>', esc_html__('Debug information', 'postcode-eu-address-validation'));
		$head .= sprintf(
			'<p class="description">%s<br>%s</p>',
			esc_html__(
				'View technical information about your system and plugin configuration.',
				'postcode-eu-address-validation'
			),
			esc_html__(
				'Please copy and provide this information when contacting support to help us resolve your issue faster.',
				'postcode-eu-address-validation'
			)
		);

		if (isset($_GET['view_debug']))
		{
			$head .= sprintf(
				'<p><a href="%s">%s</a></p>',
				admin_url('options-general.php?page=' . Options::MENU_SLUG),
				esc_html__('Hide debug information', 'postcode-eu-address-validation')
			);
		}
		else
		{
			$head .= sprintf(
				'<p><a href="%s">%s</a></p>',
				admin_url('options-general.php?page=' . Options::MENU_SLUG . '&view_debug#debug'),
				esc_html__('View debug information', 'postcode-eu-address-validation')
			);
			return $head;
		}

		$copyBtn = sprintf(
			'<a onclick="navigator.clipboard.writeText(this.nextElementSibling.textContent)">%s</a>',
			esc_html__('Copy')
		);

		$md = sprintf('## %s', 'Environment');
		$md .= PHP_EOL;
		$md .= sprintf('- **WordPress**: %s', esc_html(get_bloginfo('version')));
		$md .= PHP_EOL;
		$md .= sprintf('- **WooCommerce**: %s', defined('WC_VERSION') ? esc_html(WC_VERSION) : 'Not installed');
		$md .= PHP_EOL;
		$md .= sprintf('- **PHP**: %s', esc_html(phpversion()));
		$md .= PHP_EOL;
		$md .= sprintf('- **Database**: %s', esc_html($GLOBALS['wpdb']->db_server_info()));
		$md .= PHP_EOL;
		$serverInfo = sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'] ?? 'Unknown'));
		$md .= sprintf('- **Server**: %s', esc_html($serverInfo));
		$md .= PHP_EOL;
		$theme = wp_get_theme();
		$md .= sprintf('- **Active theme**: %s (%s)', esc_html($theme->get('Name')), esc_html($theme->get('Version')));
		$md .= PHP_EOL;
		$md .= sprintf('- **Site URL**: %s', esc_url(site_url()));
		$md .= PHP_EOL;
		$md .= sprintf('- **Current locale**: %s', esc_html(get_locale()));
		$md .= PHP_EOL;
		$md .= sprintf('- **Timezone**: %s', esc_html(wp_timezone_string()));
		$md .= PHP_EOL;

		$md .= sprintf('## %s', 'Plugin');
		$md .= PHP_EOL;
		$md .= sprintf('- **Name**: %s', esc_html(Main::NAME));
		$md .= PHP_EOL;
		$md .= sprintf('- **Version**: %s', esc_html(Main::VERSION));
		$md .= PHP_EOL;
		$md .= sprintf('- **Display mode**: %s', esc_html($this->displayMode));
		$md .= PHP_EOL;
		$md .= sprintf('- **Netherlands mode**: %s', esc_html($this->netherlandsMode));
		$md .= PHP_EOL;
		$md .= sprintf('- **Allow intl bypass**: %s', esc_html($this->allowAutofillIntlBypass));
		$md .= PHP_EOL;
		$md .= sprintf('- **Allow PO box shipping**: %s', esc_html($this->allowPoBoxShipping));
		$md .= PHP_EOL;
		$md .= sprintf('- **API disabled countries**: %s', esc_html(implode(', ', $this->_apiDisabledCountries)));
		$md .= PHP_EOL;

		$md .= sprintf('## %s', 'WooCommerce');
		$md .= PHP_EOL;
		$wcCountries = WC()->countries->get_allowed_countries();
		$countryList = array_keys($wcCountries);
		$md .= sprintf('- **Enabled countries**: %s', esc_html(implode(', ', $countryList)));
		$md .= PHP_EOL;
		$shipToDestination = get_option('woocommerce_ship_to_destination', 'N/A');
		$md .= sprintf('- **Ship to destination**: %s', esc_html($shipToDestination));
		$md .= PHP_EOL;

		$md .= $this->_getCheckoutHooksPluginsTable();

		return $head . '<div class="postcode-eu-debug code" id="debug">' . $copyBtn . '<pre>' . $md . '</pre></div>';
	}

	/**
	 * Get markdown table of plugins that hook into WooCommerce checkout.
	 *
	 * @return string
	 */
	private function _getCheckoutHooksPluginsTable(): string
	{
		$hooks = [
			'woocommerce_checkout_fields',
			'woocommerce_before_checkout_form',
			'woocommerce_after_checkout_form',
			'woocommerce_checkout_before_customer_details',
			'woocommerce_checkout_after_customer_details',
			'woocommerce_before_checkout_billing_form',
			'woocommerce_after_checkout_billing_form',
			'woocommerce_before_checkout_shipping_form',
			'woocommerce_after_checkout_shipping_form',
		];
		$pluginCallbacks = [];
		$pluginDirs = [];
		$pluginNames = [];

		foreach (wp_get_active_and_valid_plugins() as $pluginFile)
		{
			$pluginData = get_plugin_data($pluginFile);
			if ($pluginData['Name'] !== 'WooCommerce')
			{
				$pluginDirs[$pluginFile] = dirname($pluginFile);
				$pluginNames[$pluginFile] = $pluginData['Name'];
			}
		}

		global $wp_filter;
		foreach ($hooks as $hook)
		{
			if (!isset($wp_filter[$hook]))
			{
				continue;
			}

			$hookCallbacks = $wp_filter[$hook]->callbacks;
			$pluginCallbacks = array_merge($pluginCallbacks, $this->_getPluginCallbacks($hook, $hookCallbacks, $pluginDirs, $pluginNames));
		}

		if (empty($pluginCallbacks))
		{
			return '';
		}

		$md = '## Plugins with Checkout Hooks';
		$md .= PHP_EOL;
		$md .= '| Plugin | Hook | Callback | Priority |';
		$md .= PHP_EOL;
		$md .= "| --- | --- | --- | --- |";
		$md .= PHP_EOL;

		foreach ($pluginCallbacks as $item)
		{
			$md .= sprintf(
				"| %s | %s | %s | %s |",
				esc_html($item['plugin']), esc_html($item['hook']), esc_html($item['callback']), esc_html($item['priority'])
			);
			$md .= PHP_EOL;
		}

		return $md;
	}

	/**
	 * Extract plugin callbacks for a given hook.
	 *
	 * @param string $hook The hook name.
	 * @param array $hookCallbacks The callbacks registered for the hook.
	 * @param array $pluginDirs Plugin directory paths.
	 * @param array $pluginNames Plugin names.
	 * @return array List of plugin callbacks.
	 */
	private function _getPluginCallbacks($hook, $hookCallbacks, $pluginDirs, $pluginNames)
	{
		$callbacks = [];

		foreach ($hookCallbacks as $priority => $priorityCallbacks)
		{
			foreach ($priorityCallbacks as $callback)
			{
				$function = $callback['function'];
				$file = $this->_getPluginCallbackFile($function);
				if ($file === null)
				{
					continue;
				}

				foreach ($pluginDirs as $pluginFile => $dir)
				{
					if (strpos($file, $dir) === 0)
					{
						$callbacks[] = [
							'plugin' => $pluginNames[$pluginFile],
							'hook' => $hook,
							'callback' => $this->_formatPluginCallback($function),
							'priority' => $priority,
						];
						break;
					}
				}
			}
		}

		return $callbacks;
	}

	/**
	 * Get the file name of a callback function or method.
	 *
	 * @param mixed $function Callback function or method.
	 * @return string|null File name or null if not found.
	 */
	private function _getPluginCallbackFile($function)
	{
		try
		{
			if (is_string($function) || $function instanceof \Closure)
			{
				$ref = new \ReflectionFunction($function);
				return $ref->getFileName();
			}
			elseif (is_array($function) && count($function) === 2)
			{
				$ref = new \ReflectionMethod($function[0], $function[1]);
				return $ref->getFileName();
			}
		}
		catch (Exception $e) {} // Skip invalid callbacks

		return null;
	}

	/**
	 * Format callback for display.
	 *
	 * @param mixed $callback
	 * @return string
	 */
	private function _formatPluginCallback($callback): string
	{
		if (is_string($callback))
		{
			return $callback;
		}

		if (is_array($callback))
		{
			if (is_object($callback[0]))
			{
				return get_class($callback[0]) . '->' . $callback[1];
			}
			else
			{
				return $callback[0] . '::' . $callback[1];
			}
		}

		if ($callback instanceof \Closure)
		{
			return 'Closure';
		}

		return 'Unknown';
	}

	public function addPluginPage(): void
	{
		add_options_page(
			Main::NAME,
			'Address Validation',
			static::REQUIRED_USER_CAPABILITY,
			static::MENU_SLUG,
			[$this, 'show']
		);
	}

	public function save(): void
	{
		update_option(static::OPTION_KEY, $this->_getData());
	}

	public function hasKeyAndSecret(): bool
	{
		return $this->apiKey !== '' && $this->apiSecret !== '';
	}

	public function isApiActive(): bool
	{
		return $this->_apiAccountStatus === static::API_ACCOUNT_STATUS_ACTIVE && !$this->_isApiDown;
	}

	public function getApiStatusDescription(): string
	{
		switch ($this->_apiAccountStatus)
		{
			case static::API_ACCOUNT_STATUS_NEW:
				return esc_html__('new', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_ACTIVE:
				return esc_html__('active', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_INVALID_CREDENTIALS:
				return esc_html__('invalid key and/or secret', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_INACTIVE:
				return esc_html__('inactive', 'postcode-eu-address-validation');
			default:
				throw new Exception('Invalid account status value.');
		}
	}

	public function getApiStatusHint(): string
	{
		switch ($this->_apiAccountStatus)
		{
			case static::API_ACCOUNT_STATUS_NEW:
				return esc_html__('Add your Postcode.eu API subscription key and secret.', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_INVALID_CREDENTIALS:
				return esc_html__('Make sure you used the correct Postcode.eu API subscription key and secret.', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_ACTIVE:
				return esc_html__('The Postcode.eu API is successfully connected.', 'postcode-eu-address-validation');
			case static::API_ACCOUNT_STATUS_INACTIVE:
				return esc_html__('Your Postcode.eu API subscription is currently inactive, please login to your account and follow the steps to activate your account.', 'postcode-eu-address-validation');
			default:
				throw new Exception('Invalid account status value.');
		}
	}

	public function getSupportedCountries(): array
	{
		if ($this->_apiAccountInfoDateTime === null || $this->_apiAccountInfoDateTime < new DateTime(static::SUPPORTED_COUNTRY_LIST_EXPIRATION))
		{
			try
			{
				$this->_supportedCountries = Main::getInstance()->getProxy()->getClient()->internationalGetSupportedCountries();
				$this->_apiAccountInfoDateTime = new DateTime();
				$this->save();
			}
			catch (ClientException $e)
			{
				// Continue using previous, if none exists throw the exception
				if ($this->_supportedCountries === null)
				{
					throw $e;
				}
			}
		}

		return $this->_supportedCountries;
	}

	protected function _getInputRow(string $label, string $name, string $value, string $inputType, ?string $description, array $options = []): string
	{
		$id = str_replace('_', '-', static::FORM_NAME_PREFIX . $name);
		if ($inputType === 'select')
		{
			$selectOptions = [];
			foreach ($options as $option => $optionLabel)
			{
				$selectOptions[] = sprintf('<option value="%s"%s>%s</option>', $option, $option === $value ? ' selected' : '', $optionLabel);
			}

			$formElement = sprintf(
				'<select id="%s" name="%s">%s</select>',
				$id,
				static::FORM_NAME_PREFIX . $name,
				implode("\n", $selectOptions)
			);
		}
		else
		{
			$formElement = sprintf(
				'<input type="%s" id="%s" value="%s" name="%s" />',
				$inputType,
				$id,
				htmlspecialchars($value, ENT_QUOTES, get_bloginfo('charset')),
				static::FORM_NAME_PREFIX . $name
			);
		}

		return sprintf(
			'<tr><th><label for="%s">%s</label></th><td class="forminp forminp-%s">%s%s</td></tr>',
			$id,
			$label,
			$inputType,
			$formElement,
			$description !== null ? vsprintf('<p class="description">%s</p>', [$description]) : ''
		);
	}

	protected function _handleSubmit(): void
	{
		// Nonce already verified at this point.
		$existingKey = $this->apiKey;
		$existingSecret = $this->apiSecret;
		$this->_apiDisabledCountries = [];
		foreach (array_column($this->getSupportedCountries(), 'iso3') as $countryCode)
		{
			$name = static::FORM_NAME_PREFIX . static::FORM_PER_COUNTRY_NAME . $countryCode;
			if (!isset($_POST[$name]))
			{
				$this->_apiDisabledCountries[$countryCode] = $countryCode;
			}
		}

		$includedOptions = [
			'apiKey',
			'apiSecret',
			'displayMode',
			'allowAutofillIntlBypass',
			'netherlandsMode',
			'allowPoBoxShipping',
		];

		$changedOptions = [];

		foreach ($this as $option => $value)
		{
			$postName = static::FORM_NAME_PREFIX . $option;
			// Only overwrite the API secret if anything has been set
			if ($option === 'apiSecret' && ($_POST[$postName] ?? '') === '')
			{
				continue;
			}

			if (!in_array($option, $includedOptions, true))
			{
				continue;
			}

			if ($option === 'netherlandsMode')
			{
				if (isset($_POST[$postName]) && array_key_exists($_POST[$postName], $this->getNetherlandsModeDescriptions()))
				{
					$newValue = sanitize_text_field($_POST[$postName]);
				}
				else
				{
					$newValue = static::NETHERLANDS_MODE_DEFAULT;
				}
			}
			elseif ($option === 'displayMode')
			{
				if (isset($_POST[$postName]) && array_key_exists($_POST[$postName], $this->getDisplayModeDescriptions()))
				{
					$newValue = sanitize_text_field($_POST[$postName]);
				}
				else
				{
					$newValue = static::DISPLAY_MODE_DEFAULT;
				}
			}
			else
			{
				$newValue = sanitize_text_field($_POST[$postName] ?? $value);
			}

			$this->{$option} = $newValue;
			$changedOptions[$option] = $value !== $newValue;
		}

		if ($this->apiKey !== $existingKey || $this->apiSecret !== $existingSecret)
		{
			$this->_clearAccountInformation();
		}

		if ($changedOptions['allowPoBoxShipping'] && $this->allowPoBoxShipping === 'n')
		{
			// PO boxes no longer allowed, flush local storage to remove any stored PO box addresses.
			$this->_localStorageTimestamp = time();
		}

		if ($this->hasKeyAndSecret())
		{
			$this->_updateAccountInformation();
		}

		$this->save();
		// Rebuild Main's options and proxy from the saved row, so the rest of the request uses the new credentials.
		Main::getInstance()->loadOptions();
	}

	protected function _clearAccountInformation(): void
	{
		$this->_apiAccountStatus = static::API_ACCOUNT_STATUS_NEW;
		$this->_apiAccountName = null;
		$this->_apiAccountLimit = null;
		$this->_apiAccountUsage = null;
		$this->_apiAccountStartDate = null;
	}

	protected function _updateAccountInformation(): void
	{
		try
		{
			// Use this object's credentials: on submit they can differ from Main's proxy.
			$accountInformation = (new ApiClient($this->apiKey, $this->apiSecret))->accountInfo();
			if ($accountInformation['hasAccess'] ?? false)
			{
				$this->_apiAccountStatus = static::API_ACCOUNT_STATUS_ACTIVE;
				$this->_apiAccountInfoDateTime = new DateTime();
			}
			else
			{
				$this->_apiAccountStatus = static::API_ACCOUNT_STATUS_INACTIVE;
			}
			$this->_apiAccountName = $accountInformation['name'] ?? null;
			$this->_apiAccountLimit = $accountInformation['subscription']['limit'] ?? null;
			$this->_apiAccountUsage = $accountInformation['subscription']['usage'] ?? null;
			$this->_apiAccountStartDate = $accountInformation['subscription']['startDate'] ?? null;
			$this->_clearApiFailure();
		}
		catch (ServerUnavailableException | UnexpectedException | RemoteRequestException $e)
		{
			// Unreachable API says nothing about the account: keep its last known status.
			$this->registerApiDown();
		}
		catch (AuthenticationException $e)
		{
			$this->_clearAccountInformation();
			$this->_apiAccountStatus = static::API_ACCOUNT_STATUS_INVALID_CREDENTIALS;
			$this->_clearApiFailure();
		}
		catch (ForbiddenException $e)
		{
			$this->_apiAccountStatus = static::API_ACCOUNT_STATUS_INACTIVE;
			$this->_clearApiFailure();
		}
		catch (ClientException $e)
		{
			// The API responded, so it is not down; the error says nothing about the account.
			$this->_clearApiFailure();
		}
	}

	protected function _clearApiFailure(): void
	{
		$this->_apiFailedDateTime = null;
		$this->_apiFailedCount = 0;
		$this->_isApiDown = false;
	}

	protected function _getData(): array
	{
		return [
			'apiKey' => $this->apiKey,
			'apiSecret' => $this->apiSecret,
			'displayMode' => $this->displayMode,
			'allowAutofillIntlBypass' => $this->allowAutofillIntlBypass,
			'netherlandsMode' => $this->netherlandsMode,
			'apiAccountInfoDateTime' => $this->_apiAccountInfoDateTime === null ? '' : $this->_apiAccountInfoDateTime->format('Y-m-d H:i:s'),
			'supportedCountries' => wp_json_encode($this->_supportedCountries),
			'apiAccountStatus' => $this->_apiAccountStatus,
			'apiAccountName' => $this->_apiAccountName,
			'apiAccountLimit' => $this->_apiAccountLimit,
			'apiAccountUsage' => $this->_apiAccountUsage,
			'apiAccountStartDate' => $this->_apiAccountStartDate,
			'apiDisabledCountries' => $this->_apiDisabledCountries,
			'allowPoBoxShipping' => $this->allowPoBoxShipping,
			'localStorageTimestamp' => $this->_localStorageTimestamp,
			'apiFailedDateTime' => $this->_apiFailedDateTime === null ? '' : $this->_apiFailedDateTime->format('Y-m-d H:i:s'),
			'apiFailedCount' => $this->_apiFailedCount,
		];
	}

	public function hasEditableAddressFields(): bool
	{
		return $this->displayMode === static::DISPLAY_MODE_SHOW_ALL;
	}

	public function isNlModePostcodeOnly(): bool
	{
		return $this->netherlandsMode === static::NETHERLANDS_MODE_POSTCODE_ONLY;
	}

	public function getEnabledCountries(): array
	{
		$enabledCountries = [];
		foreach ($this->getSupportedCountries() as $supportedCountry)
		{
			if (in_array($supportedCountry['iso3'], $this->_apiDisabledCountries, true))
			{
				continue;
			}
			$enabledCountries[$supportedCountry['iso2']] = $supportedCountry;
		}
		return $enabledCountries;
	}

	protected function _getCountryName(array $supportedCountry): string
	{
		return WC()->countries->get_countries()[$supportedCountry['iso2']] ?? $supportedCountry['name'];
	}

	protected function getDisplayModeDescriptions(): array
	{
		return [
			static::DISPLAY_MODE_DEFAULT => esc_html__('Hide fields and show a formatted address instead (default)', 'postcode-eu-address-validation'),
			static::DISPLAY_MODE_SHOW_ON_ADDRESS => esc_html__('Hide fields until an address is selected (classic checkout only)', 'postcode-eu-address-validation'),
			static::DISPLAY_MODE_SHOW_ALL => esc_html__('Show fields', 'postcode-eu-address-validation'),
		];
	}

	protected function getNetherlandsModeDescriptions(): array
	{
		return [
			static::NETHERLANDS_MODE_DEFAULT => esc_html__('Full lookup (default)', 'postcode-eu-address-validation'),
			static::NETHERLANDS_MODE_POSTCODE_ONLY => esc_html__('Postcode and house number only', 'postcode-eu-address-validation'),
		];
	}

	public function getLocalStorageToken(): string
	{
		return hash('crc32', $this->_localStorageTimestamp . static::LOCAL_STORAGE_VERSION);
	}

	public function registerApiDown(): void
	{
		$this->_apiFailedDateTime = new DateTime();
		$this->_apiFailedCount++;
		$this->_isApiDown = true;
	}

	public function checkApiDown(): bool
	{
		if ($this->_apiFailedDateTime === null || $this->_apiFailedCount === 0)
		{
			return false;
		}

		$intervals = static::API_RETRY_INTERVALS;
		$modifier = $intervals[$this->_apiFailedCount - 1] ?? end($intervals);
		$nextCheck = (clone $this->_apiFailedDateTime)->modify($modifier);
		if ($nextCheck <= new DateTime())
		{
			$this->_updateAccountInformation();
			$this->save(); // Persist success or updated failure state
		}

		return $this->_apiFailedCount > 0;
	}
}
