<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * What a code or a challenge is for: signing in, or setting up a method.
 */
enum TwoFactorPurpose: string
{
    case LOGIN = 'login';
    case SETUP = 'setup';
}
