<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Result;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;

/**
 * What a started setup hands to the account: for an authenticator app the secret and its otpauth URI; for a code by
 * mail nothing, as the code is in the mail.
 */
final readonly class TwoFactorSetupStart
{
    /**
     * @param TwoFactorMethodType $method     The method being set up.
     * @param string|null         $secret     The plain TOTP secret, or null for a method by mail.
     * @param string|null         $otpauthUri The otpauth:// URI for the QR code, or null for a method by mail.
     */
    public function __construct(
        public TwoFactorMethodType $method,
        public ?string $secret,
        public ?string $otpauthUri,
    ) {
    }
}
