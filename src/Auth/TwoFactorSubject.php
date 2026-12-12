<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;

/**
 * An account that can have a two-factor method: a User or a SuperAdminUser.
 *
 * The owner type and the id together identify the account, as both kinds have their own ids.
 */
interface TwoFactorSubject
{
    public function getId(): ?int;

    public function getTwoFactorOwnerType(): TwoFactorOwnerType;

    /**
     * @return string|null The address a code by mail goes to, or null when the account has none.
     */
    public function getTwoFactorEmail(): ?string;

    /**
     * @return string The name shown in an authenticator app.
     */
    public function getTwoFactorAccountName(): string;
}
