<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The proof of a confirmed action is invalid, expired, for another account or action, or already used.
 */
final class TwoFactorActionNotConfirmedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The action was not confirmed with the second factor.');
    }
}
