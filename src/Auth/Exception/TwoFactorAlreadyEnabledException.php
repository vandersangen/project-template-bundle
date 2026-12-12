<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * A setup was started or confirmed while the account already has a confirmed two-factor method.
 */
final class TwoFactorAlreadyEnabledException extends LogicException
{
    public function __construct()
    {
        parent::__construct('Two-factor authentication is already enabled for the account.');
    }
}
