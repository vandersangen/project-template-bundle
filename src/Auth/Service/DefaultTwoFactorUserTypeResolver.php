<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

/**
 * Every account is of the user type 'default'.
 */
final readonly class DefaultTwoFactorUserTypeResolver implements TwoFactorUserTypeResolverInterface
{
    /**
     * @param TwoFactorSubject $subject The account that signs in.
     *
     * @return string Always 'default'.
     */
    public function resolveUserTypeOf(TwoFactorSubject $subject): string
    {
        return 'default';
    }
}
