<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Result;

/**
 * The subject and HTML of a mail with a two-factor code.
 */
final readonly class TwoFactorCodeMail
{
    /**
     * @param string $subject The subject; it never contains the code.
     * @param string $html    The HTML body.
     */
    public function __construct(public string $subject, public string $html)
    {
    }
}
