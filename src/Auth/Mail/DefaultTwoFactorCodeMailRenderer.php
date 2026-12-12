<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Mail;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorCodeMail;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Mail\Template\DefaultMailTemplate;

/**
 * Renders the bundle's built-in mail with a two-factor code, in Dutch.
 */
final readonly class DefaultTwoFactorCodeMailRenderer implements TwoFactorCodeMailRendererInterface
{
    private const string SUBJECT = 'Je inlogcode';

    /**
     * @param TwoFactorSubject $subject      The account the code is for.
     * @param string           $code         The code, or the mask for the stored copy.
     * @param int              $validMinutes How many minutes the code is valid.
     */
    public function render(
        TwoFactorSubject $subject,
        #[SensitiveParameter] string $code,
        int $validMinutes,
    ): TwoFactorCodeMail {
        $html = strtr(DefaultMailTemplate::load(DefaultMailTemplate::TWO_FACTOR_CODE), [
            '{{ code }}' => htmlspecialchars($code, ENT_QUOTES | ENT_HTML5),
            '{{ validMinutes }}' => (string) $validMinutes,
        ]);

        return new TwoFactorCodeMail(self::SUBJECT, $html);
    }
}
