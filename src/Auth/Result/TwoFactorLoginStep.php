<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Result;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorLoginStepType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;

/**
 * The step a login takes after a valid password.
 */
final readonly class TwoFactorLoginStep
{
    /**
     * @param TwoFactorLoginStepType          $type         What the login needs now.
     * @param TwoFactorMethodType|null        $method       The confirmed method whose code is asked for, or null.
     * @param string|null                     $challenge    The login or setup challenge, or null when complete.
     * @param array<int, TwoFactorMethodType> $setupMethods The methods the account may set up, when required.
     */
    private function __construct(
        public TwoFactorLoginStepType $type,
        public ?TwoFactorMethodType $method,
        public ?string $challenge,
        public array $setupMethods,
    ) {
    }

    /**
     * @return self The password is enough: the login gets its token.
     */
    public static function complete(): self
    {
        return new self(TwoFactorLoginStepType::COMPLETE, null, null, []);
    }

    /**
     * @param TwoFactorMethodType $method    The confirmed method; for the method by mail the code is sent already.
     * @param string              $challenge The login challenge.
     *
     * @return self A code of the confirmed method is asked for.
     */
    public static function codeRequired(TwoFactorMethodType $method, string $challenge): self
    {
        return new self(TwoFactorLoginStepType::CODE_REQUIRED, $method, $challenge, []);
    }

    /**
     * @param string                          $challenge    The setup challenge.
     * @param array<int, TwoFactorMethodType> $setupMethods The methods the account may set up.
     *
     * @return self The account must set up a method before it gets a token.
     */
    public static function setupRequired(string $challenge, array $setupMethods): self
    {
        return new self(TwoFactorLoginStepType::SETUP_REQUIRED, null, $challenge, $setupMethods);
    }
}
