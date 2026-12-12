<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * How a login proves its second factor: a code from an authenticator app, or a code sent by mail.
 */
enum TwoFactorMethodType: string
{
    case TOTP = 'totp';
    case EMAIL = 'email';
}
