<?php

namespace PostcodeNl\AddressAutocomplete\Exception;

defined('ABSPATH') || exit;

/** Unhandled HTTP status; the code is that status. */
class UnexpectedException extends ClientException
{
	public function isOutage(): bool
	{
		return $this->getCode() >= 500;
	}
}
