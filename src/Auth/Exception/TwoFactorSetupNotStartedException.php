<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * A setup was confirmed while none was started.
 */
final class TwoFactorSetupNotStartedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No two-factor setup was started for the account.');
    }
}
