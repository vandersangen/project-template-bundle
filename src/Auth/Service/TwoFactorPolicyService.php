<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

/**
 * Tells which two-factor mode and methods count for an account and how a code by mail behaves, from the project config.
 */
final readonly class TwoFactorPolicyService
{
    /**
     * @param TwoFactorUserTypeResolverInterface                         $userTypeResolver The resolver of the project.
     * @param array<string, array{mode: string, methods?: list<string>}> $userTypes        The configured user types;
     *                                                                                     empty or no methods: those
     *                                                                                     of the project.
     * @param array<int, string>                                         $methods          The methods of the project.
     * @param array<string, int>                                         $emailCode        The configured code settings.
     */
    public function __construct(
        private TwoFactorUserTypeResolverInterface $userTypeResolver,
        private array $userTypes,
        private array $methods,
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
        return TwoFactorMode::from($this->userTypeOf($subject)['mode']);
    }

    /**
     * Which methods the account may set up. A method that was confirmed before it was taken out of the config keeps
     * working at login; it only cannot be set up again.
     *
     * @param TwoFactorSubject $subject The account.
     *
     * @return list<TwoFactorMethodType> The methods of the account's user type, else those of the project.
     *
     * @throws UnknownTwoFactorUserTypeException When the resolved type is not configured.
     */
    public function methodsFor(TwoFactorSubject $subject): array
    {
        $methods = $this->userTypeOf($subject)['methods'] ?? [];

        if ($methods === []) {
            $methods = $this->methods;
        }

        return array_map(TwoFactorMethodType::from(...), array_values($methods));
    }

    /**
     * @param TwoFactorSubject    $subject The account.
     * @param TwoFactorMethodType $method  The method to set up.
     *
     * @return bool Whether the account may set up the method.
     *
     * @throws UnknownTwoFactorUserTypeException When the resolved type is not configured.
     */
    public function allowsMethodFor(TwoFactorSubject $subject, TwoFactorMethodType $method): bool
    {
        return in_array($method, $this->methodsFor($subject), true);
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

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return array{mode: string, methods?: list<string>} The config of the account's user type.
     *
     * @throws UnknownTwoFactorUserTypeException When the resolved type is not configured.
     */
    private function userTypeOf(TwoFactorSubject $subject): array
    {
        $userType = $this->userTypeResolver->resolveUserTypeOf($subject);

        if (!isset($this->userTypes[$userType])) {
            throw UnknownTwoFactorUserTypeException::forType($userType);
        }

        return $this->userTypes[$userType];
    }
}
