<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * The account's user type requires two-factor, but none of its methods can be set up for the account (for example
 * only the method by mail is allowed and the account has no address): the login cannot go on.
 */
final class NoTwoFactorMethodAvailableException extends LogicException
{
    public function __construct()
    {
        parent::__construct('No two-factor method can be set up for the account, while its user type requires one.');
    }
}
