<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Result;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;

/**
 * The owner a valid challenge was minted for.
 */
final readonly class TwoFactorChallengeClaim
{
    /**
     * @param TwoFactorOwnerType $ownerType Whether the owner is a user or a super admin.
     * @param int                $ownerId   The id of the owner within its type.
     */
    public function __construct(public TwoFactorOwnerType $ownerType, public int $ownerId)
    {
    }
}
