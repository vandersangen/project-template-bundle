<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Mail;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorCodeMail;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Mail\Template\DefaultMailTemplate;

/**
 * Renders the bundle's built-in mail with a two-factor code, in Dutch.
 *
 * A login code says what to do when it was not the owner signing in, with a link to the password reset of the project
 * (two_factor.email_code.password_reset_url, for a super admin super_admin_password_reset_url) when one is configured.
 */
final readonly class DefaultTwoFactorCodeMailRenderer implements TwoFactorCodeMailRendererInterface
{
    private const string CHANGE_PASSWORD = 'Verander dan je wachtwoord';

    /**
     * @param string|null $passwordResetUrl           The page where a user changes a forgotten password, or null.
     * @param string|null $superAdminPasswordResetUrl The page where a super admin does, or null.
     */
    public function __construct(
        private ?string $passwordResetUrl = null,
        private ?string $superAdminPasswordResetUrl = null,
    ) {
    }

    /**
     * @param TwoFactorSubject $subject      The account the code is for.
     * @param TwoFactorPurpose $purpose      What the code is for.
     * @param string           $code         The code, or the mask for the stored copy.
     * @param int              $validMinutes How many minutes the code is valid.
     */
    public function render(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        #[SensitiveParameter] string $code,
        int $validMinutes,
    ): TwoFactorCodeMail {
        $title = $this->titleFor($purpose);

        $html = strtr(DefaultMailTemplate::load(DefaultMailTemplate::TWO_FACTOR_CODE), [
            '{{ title }}' => $title,
            '{{ intro }}' => $this->introFor($purpose),
            '{{ code }}' => $this->escape($code),
            '{{ validMinutes }}' => (string) $validMinutes,
            '{{ notice }}' => $this->noticeFor($subject, $purpose),
        ]);

        return new TwoFactorCodeMail($title, $html);
    }

    /**
     * @param TwoFactorPurpose $purpose What the code is for.
     *
     * @return string The subject and heading of the mail.
     */
    private function titleFor(TwoFactorPurpose $purpose): string
    {
        return match ($purpose) {
            TwoFactorPurpose::LOGIN => 'Je inlogcode',
            TwoFactorPurpose::SETUP => 'Je code om tweestapsverificatie in te stellen',
            TwoFactorPurpose::CONFIRM_ACTION => 'Je bevestigingscode',
            TwoFactorPurpose::DISABLE => 'Je code om tweestapsverificatie uit te zetten',
        };
    }

    /**
     * @param TwoFactorPurpose $purpose What the code is for.
     *
     * @return string The sentence above the code.
     */
    private function introFor(TwoFactorPurpose $purpose): string
    {
        return match ($purpose) {
            TwoFactorPurpose::LOGIN => 'Gebruik deze code om in te loggen:',
            TwoFactorPurpose::SETUP => 'Gebruik deze code om tweestapsverificatie in te stellen:',
            TwoFactorPurpose::CONFIRM_ACTION => 'Gebruik deze code om je actie te bevestigen:',
            TwoFactorPurpose::DISABLE => 'Gebruik deze code om tweestapsverificatie uit te zetten:',
        };
    }

    /**
     * @param TwoFactorSubject $subject The account the code is for.
     * @param TwoFactorPurpose $purpose What the code is for.
     *
     * @return string The HTML of the sentence for an owner who did not ask for the code.
     */
    private function noticeFor(TwoFactorSubject $subject, TwoFactorPurpose $purpose): string
    {
        if ($purpose !== TwoFactorPurpose::LOGIN) {
            return 'Heb je deze code niet aangevraagd? Dan kun je deze mail negeren.';
        }

        $url = $subject->getTwoFactorOwnerType() === TwoFactorOwnerType::SUPER_ADMIN
            ? $this->superAdminPasswordResetUrl
            : $this->passwordResetUrl;
        $changePassword = $url === null || $url === ''
            ? self::CHANGE_PASSWORD
            : sprintf('<a href="%s">%s</a>', $this->escape($url), self::CHANGE_PASSWORD);

        return sprintf('Was jij dit niet? %s: er is geprobeerd in te loggen op je account.', $changePassword);
    }

    /**
     * @param string $text The text to put in the HTML.
     *
     * @return string The text with its special characters escaped.
     */
    private function escape(#[SensitiveParameter] string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5);
    }
}
