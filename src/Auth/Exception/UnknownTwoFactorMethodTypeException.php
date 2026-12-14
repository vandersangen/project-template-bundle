<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Exception;

use LogicException;

/**
 * A two-factor method type is missing from two_factor_method_types: the migrations or the master data did not run.
 */
final class UnknownTwoFactorMethodTypeException extends LogicException
{
    /**
     * @param string $cid The cid that was asked for.
     */
    public static function forCid(string $cid): self
    {
        return new self(sprintf(
            'Two-factor method type "%s" is missing from two_factor_method_types; run the migrations.',
            $cid,
        ));
    }
}
