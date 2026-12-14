<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Enum;

/**
 * What a login needs after the password: nothing more, a code of the confirmed method, or setting up a method first.
 */
enum TwoFactorLoginStepType: string
{
    case COMPLETE = 'complete';
    case CODE_REQUIRED = 'code_required';
    case SETUP_REQUIRED = 'setup_required';
}
