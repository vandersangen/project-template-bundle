<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * What a code or a challenge is for: signing in, setting up a method, confirming an action of a signed-in account
 * (a code only, TwoFactorConfirmationService), or switching two-factor off (a code only, TwoFactorSetupService).
 */
enum TwoFactorPurpose: string
{
    case LOGIN = 'login';
    case SETUP = 'setup';
    case CONFIRM_ACTION = 'confirm_action';
    case DISABLE = 'disable';
}
