<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;

/**
 * A new code by mail was asked before resend_after_seconds passed since the previous one.
 */
final class TwoFactorCodeResendTooSoonException extends RuntimeException
{
    /**
     * @param int $retryAfterSeconds How many seconds to wait before a new code can be sent.
     */
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct(sprintf('A new two-factor code can be sent in %d seconds.', $retryAfterSeconds));
    }
}
