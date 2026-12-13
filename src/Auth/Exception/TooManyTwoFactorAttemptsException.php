<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The account tried a second factor as often as the setting verify_limit allows within its interval.
 */
final class TooManyTwoFactorAttemptsException extends RuntimeException
{
    /**
     * @param int $retryAfterSeconds How many seconds until a new attempt is allowed.
     */
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct(sprintf(
            'Too many attempts at a second factor for this account; retry in %d seconds.',
            $retryAfterSeconds,
        ));
    }
}
