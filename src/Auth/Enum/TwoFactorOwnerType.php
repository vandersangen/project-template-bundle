<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * Whose two-factor data it is: a user of the project, or a super admin.
 */
enum TwoFactorOwnerType: string
{
    case USER = 'user';
    case SUPER_ADMIN = 'super_admin';
}
