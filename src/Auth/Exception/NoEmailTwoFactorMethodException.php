<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * A login code by mail was asked for an account whose confirmed two-factor method is not the method by mail.
 */
final class NoEmailTwoFactorMethodException extends LogicException
{
    public function __construct()
    {
        parent::__construct('The account has no confirmed two-factor method by mail.');
    }
}
