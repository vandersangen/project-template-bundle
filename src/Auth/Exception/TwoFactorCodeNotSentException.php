<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use RuntimeException;
use Throwable;

/**
 * The mailer could not send the mail with a two-factor code; the transport error is the previous exception.
 */
final class TwoFactorCodeNotSentException extends RuntimeException
{
    /**
     * @param Throwable $previous The error of the mail transport.
     */
    public function __construct(Throwable $previous)
    {
        parent::__construct('The mail with the two-factor code could not be sent.', 0, $previous);
    }
}
