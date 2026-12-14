<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Mail;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorCodeMail;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Renders the mail with a two-factor code.
 *
 * The bundle ships {@see DefaultTwoFactorCodeMailRenderer}. A project with its own copy or brand aliases this
 * interface to its own renderer in its services configuration. The renderer is also called with a mask in place of
 * the code, to make the body that is stored, so it must show the code only where the code was passed and never put it
 * in the subject. A login code (purpose login) tells the owner what to do when it was not them signing in.
 */
interface TwoFactorCodeMailRendererInterface
{
    /**
     * @param TwoFactorSubject $subject      The account the code is for.
     * @param TwoFactorPurpose $purpose      What the code is for: signing in, setting up a method, confirming an
     *                                       action or switching two-factor off.
     * @param string           $code         The code, or the mask for the stored copy.
     * @param int              $validMinutes How many minutes the code is valid.
     */
    public function render(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        #[SensitiveParameter] string $code,
        int $validMinutes,
    ): TwoFactorCodeMail;
}
