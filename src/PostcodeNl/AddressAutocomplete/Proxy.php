<?php

namespace PostcodeNl\AddressAutocomplete;

defined('ABSPATH') || exit;

use PostcodeNl\AddressAutocomplete\Exception\AuthenticationException;
use PostcodeNl\AddressAutocomplete\Exception\BadRequestException;
use PostcodeNl\AddressAutocomplete\Exception\ClientException;
use PostcodeNl\AddressAutocomplete\Exception\Exception;
use PostcodeNl\AddressAutocomplete\Exception\ForbiddenException;
use PostcodeNl\AddressAutocomplete\Exception\InvalidPostcodeException;
use PostcodeNl\AddressAutocomplete\Exception\InvalidSessionValueException;
use PostcodeNl\AddressAutocomplete\Exception\NotFoundException;

class Proxy
{
	public const AJAX_AUTOCOMPLETE = 'postcodenl_address_autocomplete';
	public const AJAX_GET_DETAILS = 'postcodenl_address_get_details';
	public const AJAX_DUTCH_ADDRESS_LOOKUP = 'postcodenl_address_dutch_address_lookup';
	public const AJAX_VALIDATE = 'postcodenl_address_validate';
	public const NONCE_ACTION = 'postcode_eu_api_nonce';

	/** @var ApiClient */
	protected $_client;
	/** @var string|null */
	protected $_session;


	public function __construct(string $apiKey, string $apiSecret)
	{
		$this->_client = new ApiClient($apiKey, $apiSecret);
	}

	public function autocomplete(): void
	{
		$this->_verifyRequest();
		$this->_populateSession();
		$context = sanitize_text_field(wp_unslash($_GET['context']));
		$term = base64_decode(sanitize_text_field(wp_unslash($_GET['term']))); // Base64 is used to preserve whitespace.

		try
		{
			$this->_outputJsonResponse(
				$this->_client->internationalAutocomplete(
					$context,
					$term,
					$this->_session,
					$this->_getLanguage())
			);
		}
		catch (ClientException $e)
		{
			$this->_handleException($e);
		}
	}

	public function getDetails(): void
	{
		$this->_verifyRequest();
		$this->_populateSession();
		$context = sanitize_text_field(wp_unslash($_GET['context']));

		try
		{
			$result = $this->_client->internationalGetDetails($context, $this->_session);
			$result['address']['streetLine'] = $this->_getStreetLine($result);
			$result['address']['postcode'] = wc_format_postcode($result['address']['postcode'], $result['country']['iso2Code']);

			$states = WC()->countries->get_states($result['country']['iso2Code']);
			if (!empty($states))
			{
				$result['address']['province'] = $this->_getStateCode($result);
			}

			$this->_outputJsonResponse($result);
		}
		catch (ClientException $e)
		{
			$this->_handleException($e);
		}
	}

	/**
	 * Get street line from an address details response.
	 *
	 * The result is to be used in the first street address field.
	 *
	 * @param array $addressDetails
	 * @return string - Street line formatted according to country.
	 */
	private function _getStreetLine(array $addressDetails): string
	{
		$address = $addressDetails['address'];
		$countryIso2 = $addressDetails['country']['iso2Code'];
		if ($countryIso2 === 'LU')
		{
			return $address['building'] . ', ' . $address['street'];
		}
		elseif ($countryIso2 === 'FR')
		{
			return trim($address['building'] . ' ' . $address['street']);
		}
		elseif ($countryIso2 === 'GB')
		{
			$building = $addressDetails['details']['gbrBuilding'];
			if ($address['street'] === '')
			{
				return $address['building'];
			}
			elseif ($building['number'] === null && $building['addition'] === null)
			{
				return $address['building'] . ', ' . $address['street'];
			}
			else
			{
				return $address['building'] . ' ' . $address['street'];
			}
		}

		return trim($address['street'] . ' ' . $address['building']);
	}

	/**
	 * Get state code from address details response or mapping.
	 *
	 * @param array $addressDetails
	 * @return string|null - State code if any, else null
	 */
	private function _getStateCode(array $addressDetails): ?string
	{
		$countryIso3 = $addressDetails['country']['iso3Code'];
		switch ($countryIso3)
		{
			case 'CHE': return $addressDetails['details']['cheCanton']['code'];
			case 'ITA': return $addressDetails['details']['itaTerritory']['code'];
			case 'ESP':
				$name = $addressDetails['details']['espProvince']['name'];
			break;
			case 'DEU':
				$name = $addressDetails['details']['deuFederalState']['name'];
			break;
			default: return null;
		}

		$stateCodes = require Main::$pluginDirPath . 'src/state-codes.php';
		if (!isset($stateCodes[$countryIso3][$name]))
		{
			// The map in src/state-codes.php no longer matches the API's names.
			wc_get_logger()->warning(
				sprintf('No WooCommerce state code for %s province `%s`.', $countryIso3, $name),
				['source' => 'PostcodeNl-WooCommerce-' . Main::VERSION]
			);

			return null;
		}

		return $stateCodes[$countryIso3][$name];
	}

	public function dutchAddressLookup(): void
	{
		$this->_verifyRequest();

		$postcode = sanitize_text_field(wp_unslash($_GET['postcode']));
		$houseNumberAndAddition = sanitize_text_field(wp_unslash($_GET['houseNumberAndAddition']));

		/** @var array $matches */
		preg_match('/^(?<houseNumber>\d{1,5})(?<addition>\D.*)?$/', $houseNumberAndAddition, $matches);
		$houseNumber = isset($matches['houseNumber']) ? (int)$matches['houseNumber'] : null;
		$houseNumberAddition = isset($matches['addition']) ? trim($matches['addition']) : null;
		$address = null;

		if ($houseNumber === null)
		{
			$this->_handleException(new Exception('Missing house number.'));
		}

		try
		{
			$address = $this->_client->dutchAddressByPostcode($postcode, (int)$houseNumber, $houseNumberAddition);
			$status = 'valid';

			if (
				(strcasecmp($address['houseNumberAddition'] ?? '', $houseNumberAddition ?? '') != 0)
				|| (!empty($address['houseNumberAdditions']) && is_null($address['houseNumberAddition']))
			)
			{
				$status = 'houseNumberAdditionIncorrect';
				$address['unknownHouseNumberAddition'] = $houseNumberAddition;
			}

			$address['postcode'] = wc_format_postcode($address['postcode'], 'NL');
			$address['building'] = trim(sprintf('%s %s', $address['houseNumber'], $address['houseNumberAddition']));
			$address['streetLine'] = trim(sprintf('%s %s %s', $address['street'], $address['houseNumber'], $address['houseNumberAddition']));
		}
		catch (NotFoundException $e)
		{
			$status = 'notFound';
		}
		catch (ClientException $e)
		{
			$status = null;
			$this->_handleException($e);
		}

		$this->_outputJsonResponse([
			'status' => $status,
			'address' => $address,
		]);
	}

	public function validate(): void
	{
		$this->_verifyRequest();

		$params = [];
		foreach (['country', 'postcode', 'locality', 'street', 'building', 'region', 'streetAndBuilding'] as $name)
		{
			if (isset($_GET[$name]))
			{
				$params[$name] = sanitize_text_field(wp_unslash($_GET[$name]));
			}
		}

		if (empty($params['country']))
		{
			$this->_handleException(new Exception('Country not specified.'));
		}

		try
		{
			$result = $this->_client->validate(...$params);
		}
		catch (ClientException $e)
		{
			$this->_handleException($e);
			return;
		}

		foreach ($result['matches'] as &$m)
		{
			if (in_array($m['status']['validationLevel'], ['Building', 'BuildingPartial'], true))
			{
				$m['address']['streetLine'] = $this->_getStreetLine($m);
			}

			if (is_string($m['address']['postcode']))
			{
				$m['address']['postcode'] = wc_format_postcode($m['address']['postcode'], $result['country']['iso2Code']);
			}
		}

		$this->_outputJsonResponse($result);
	}

	public function getClient(): ApiClient
	{
		return $this->_client;
	}

	protected function _outputJsonResponse(array $response): void
	{
		// Repeat the cache control header from the API response if it is available
		$this->_repeatCacheControlHeader($this->_client->getApiCallResponseHeaders());

		// WordPress seems to be in the habit of setting the expires header to `Wed, 11 Jan 1984 05:00:00 GMT`, there is no need for that
		header_remove('Expires');
		// The response is JSON
		header('Content-type: application/json');
		// wp_die resets the cache control headers, so die regularly
		die(wp_json_encode($response));
	}

	protected function _repeatCacheControlHeader(array $apiResponseHeaders): void
	{
		if (!isset($apiResponseHeaders['cache-control']))
		{
			return;
		}

		header('Cache-Control: ' . $apiResponseHeaders['cache-control']);
	}

	protected function _populateSession(): void
	{
		$sessionHeaderKey = 'HTTP_' . str_replace('-', '_', strtoupper(ApiClient::SESSION_HEADER_KEY));
		if (!isset($_SERVER[$sessionHeaderKey]))
		{
			$this->_handleException(
				new Exception(sprintf('Missing HTTP session header `%s`.', ApiClient::SESSION_HEADER_KEY))
			);
		}
		$this->_session = sanitize_text_field(wp_unslash($_SERVER[$sessionHeaderKey]));
	}

	protected function _logException(\Exception $e): array
	{
		/** @var \WC_Logger $logger */
		$logger = wc_get_logger();

		$wooCommerceErrorContext = [
			'source' => 'PostcodeNl-WooCommerce-' . Main::VERSION,
			'exception' => get_class($e),
			'stackTrace' => $e->getTraceAsString(),
		];

		if ($e instanceof AuthenticationException || $e instanceof ForbiddenException)
		{
			$logger->alert($e->getMessage(), $wooCommerceErrorContext);
		}
		elseif ($e instanceof InvalidSessionValueException || $e instanceof NotFoundException)
		{
			$logger->critical($e->getMessage(), $wooCommerceErrorContext);
		}
		elseif ($e instanceof Exception)
		{
			$logger->warning($e->getMessage(), $wooCommerceErrorContext);
		}
		else
		{
			$logger->error($e->getMessage(), $wooCommerceErrorContext);
		}

		return ['error' => true, 'message' => $e->getMessage()];
	}

	/**
	 * @param ClientException|Exception $e
	 */
	protected function _handleException(\Exception $e): void
	{
		// The frontend falls back to manual address entry on 503 and shows an error message on other failures.
		if ($e instanceof ClientException && $e->isOutage())
		{
			Main::getInstance()->registerApiDown();
			$status = 503;
		}
		elseif ($e instanceof ForbiddenException)
		{
			$status = 403;
		}
		elseif (
			$e instanceof Exception
			|| $e instanceof BadRequestException
			|| $e instanceof InvalidPostcodeException
			|| $e instanceof InvalidSessionValueException
		)
		{
			$status = 400;
		}
		else
		{
			$status = 502;
		}

		$response = $this->_logException($e);
		wp_die(wp_json_encode($response), $status);
	}

	protected function _getLanguage(): ?string
	{
		$locale = \get_locale();

		if (preg_match('~^\w{2}_\w{2}$~', $locale) === 1)
		{
			return str_replace('_', '-', $locale);
		}

		return null;
	}

	protected function _verifyRequest(): void
	{
		if (!check_ajax_referer(static::NONCE_ACTION, '_wpnonce', false))
		{
			$this->_handleException(new ForbiddenException('Invalid or missing nonce.'));
		}
	}
}
