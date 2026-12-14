<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * Whether an account of a user type may, or must, use two-factor authentication.
 */
enum TwoFactorMode: string
{
    case OFF = 'off';
    case OPTIONAL = 'optional';
    case REQUIRED = 'required';
}
