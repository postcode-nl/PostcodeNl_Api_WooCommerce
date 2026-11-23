<?php

namespace PostcodeNl\AddressAutocomplete\Exception;

defined('ABSPATH') || exit;

class RemoteRequestException extends ClientException
{
	public function isOutage(): bool
	{
		return true;
	}
}