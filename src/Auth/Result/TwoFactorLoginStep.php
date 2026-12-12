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
     * @param bool|null                       $codeSent     For the method by mail whether a new code was mailed;
     *                                                      null for other steps and methods.
     */
    private function __construct(
        public TwoFactorLoginStepType $type,
        public ?TwoFactorMethodType $method,
        public ?string $challenge,
        public array $setupMethods,
        public ?bool $codeSent = null,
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
     * @param TwoFactorMethodType $method    The confirmed method.
     * @param string              $challenge The login challenge.
     * @param bool|null           $codeSent  For the method by mail whether a new code was mailed now; false when the
     *                                       previous one still counts or the hourly limit is reached, so only an
     *                                       earlier code or a backup code can be used. Null for an app.
     *
     * @return self A code of the confirmed method, or a backup code, is asked for.
     */
    public static function codeRequired(TwoFactorMethodType $method, string $challenge, ?bool $codeSent = null): self
    {
        return new self(TwoFactorLoginStepType::CODE_REQUIRED, $method, $challenge, [], $codeSent);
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
