<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The challenge handed back is invalid, tampered with, expired, of another purpose, or its account is gone.
 */
final class InvalidTwoFactorChallengeException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The two-factor challenge is invalid or expired.');
    }
}
