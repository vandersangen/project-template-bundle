<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * An action was to be confirmed with the second factor by an account without a confirmed method.
 */
final class TwoFactorNotEnabledException extends LogicException
{
    public function __construct()
    {
        parent::__construct('The account has no confirmed two-factor method.');
    }
}
