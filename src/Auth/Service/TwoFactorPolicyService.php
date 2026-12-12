<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

/**
 * Tells which two-factor mode counts for an account and how a code by mail behaves, from the project config.
 */
final readonly class TwoFactorPolicyService
{
    /**
     * @param TwoFactorUserTypeResolverInterface $userTypeResolver The resolver of the project.
     * @param array<string, array{mode: string}> $userTypes        The configured user types.
     * @param array<string, int> $emailCode        The configured code settings.
     */
    public function __construct(
        private TwoFactorUserTypeResolverInterface $userTypeResolver,
        private array $userTypes,
        private array $emailCode,
    ) {
    }

    /**
     * @param TwoFactorSubject $subject The account that signs in.
     *
     * @return TwoFactorMode The mode of the account's user type.
     *
     * @throws UnknownTwoFactorUserTypeException When the resolved type is not configured.
     */
    public function modeFor(TwoFactorSubject $subject): TwoFactorMode
    {
        $userType = $this->userTypeResolver->resolveUserTypeOf($subject);

        if (!isset($this->userTypes[$userType])) {
            throw UnknownTwoFactorUserTypeException::forType($userType);
        }

        return TwoFactorMode::from($this->userTypes[$userType]['mode']);
    }

    /**
     * @return array{length: int, valid_minutes: int, max_attempts: int, resend_after_seconds: int, max_per_hour: int}
     */
    public function emailCodeSettings(): array
    {
        /** @var array{length: int, valid_minutes: int, max_attempts: int, resend_after_seconds: int, max_per_hour: int} $settings */
        $settings = $this->emailCode;

        return $settings;
    }
}
