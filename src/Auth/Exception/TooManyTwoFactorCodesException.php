<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The account got as many codes by mail in the last hour as the setting max_per_hour allows.
 */
final class TooManyTwoFactorCodesException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Too many two-factor codes were sent to this account in the last hour.');
    }
}
