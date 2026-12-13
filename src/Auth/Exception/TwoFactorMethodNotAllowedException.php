<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * A setup was started with a method that the project, or the account's user type, does not allow.
 */
final class TwoFactorMethodNotAllowedException extends LogicException
{
    public function __construct()
    {
        parent::__construct('This two-factor method is not available for the account\'s user type.');
    }
}
