<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * The account got as many codes by mail in the last hour as the setting max_per_hour allows.
 */
final class TooManyTwoFactorCodesException extends RuntimeException
{
    /**
     * @param int $retryAfterSeconds How many seconds until the oldest code of the hour no longer counts.
     */
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct(sprintf(
            'Too many two-factor codes were sent to this account in the last hour; retry in %d seconds.',
            $retryAfterSeconds,
        ));
    }
}
