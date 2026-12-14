<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * The user type resolver answered a key that is not in project_template.two_factor.user_types.
 */
final class UnknownTwoFactorUserTypeException extends LogicException
{
    public static function forType(string $userType): self
    {
        return new self(sprintf('Two-factor user type "%s" is not configured.', $userType));
    }
}
