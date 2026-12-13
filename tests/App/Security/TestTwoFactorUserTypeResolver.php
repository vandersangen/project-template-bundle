<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\App\Security;

use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

/**
 * A user whose email starts with "required-" is a member, one starting with "off-" an outsider (mode off), one
 * starting with "unknown-" of a type that is not configured, "apponly-" may only use an app and must, "mailonly-" may
 * only use the mail; everyone else (a super admin included) is an admin.
 */
final readonly class TestTwoFactorUserTypeResolver implements TwoFactorUserTypeResolverInterface
{
    /**
     * @param TwoFactorSubject $subject The account that signs in.
     *
     * @return string Key of a user type of the test config.
     */
    public function resolveUserTypeOf(TwoFactorSubject $subject): string
    {
        if (str_starts_with((string) $subject->getTwoFactorEmail(), 'required-')) {
            return 'member';
        }

        if (str_starts_with((string) $subject->getTwoFactorEmail(), 'off-')) {
            return 'outsider';
        }

        if (str_starts_with((string) $subject->getTwoFactorEmail(), 'unknown-')) {
            return 'unconfigured';
        }

        foreach (['apponly', 'mailonly'] as $userType) {
            if (str_starts_with((string) $subject->getTwoFactorEmail(), sprintf('%s-', $userType))) {
                return $userType;
            }
        }

        return 'admin';
    }
}
