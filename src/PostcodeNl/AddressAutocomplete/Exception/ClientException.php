<?php

namespace PostcodeNl\AddressAutocomplete\Exception;

defined('ABSPATH') || exit;

class ClientException extends \Exception
{
	/** Whether this failure means the API could not be reached. */
	public function isOutage(): bool
	{
		return false;
	}
}