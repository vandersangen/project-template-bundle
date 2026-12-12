<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth;

/**
 * Says to which user type (a key of project_template.two_factor.user_types) an account belongs.
 *
 * The default implementation answers 'default' for everyone. A project alias this interface to its own
 * implementation when it configures more than one type.
 */
interface TwoFactorUserTypeResolverInterface
{
    /**
     * @param TwoFactorSubject $subject The account that signs in.
     *
     * @return string A key of the configured user types.
     */
    public function resolveUserTypeOf(TwoFactorSubject $subject): string;
}
