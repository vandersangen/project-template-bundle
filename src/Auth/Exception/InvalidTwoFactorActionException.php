<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use InvalidArgumentException;

/**
 * The name of an action to confirm is not a-z, then up to 63 of a-z, 0-9, dot, dash and underscore.
 */
final class InvalidTwoFactorActionException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The action to confirm is not a valid name.');
    }
}
