<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The two-factor code typed in is wrong, expired or used up.
 */
final class InvalidTwoFactorCodeException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The two-factor code is invalid.');
    }
}
