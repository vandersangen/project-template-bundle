<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * A setup was started for an account whose user type has two-factor mode off: a method could not protect it.
 */
final class TwoFactorNotAvailableException extends LogicException
{
    public function __construct()
    {
        parent::__construct('Two-factor authentication is not available for the account\'s user type.');
    }
}
