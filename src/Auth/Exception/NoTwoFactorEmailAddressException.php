<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * A code by mail was asked for an account that has no mail address.
 */
final class NoTwoFactorEmailAddressException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The account has no mail address to send a two-factor code to.');
    }
}
