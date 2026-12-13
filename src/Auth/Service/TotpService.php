<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use OTPHP\TOTP;
use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * TOTP (RFC 6238) helper for opt-in two-factor authentication.
 *
 * Secrets are handled in plaintext here but are always stored encrypted at
 * rest via {@see CredentialEncryptor} (encryptSecret/decryptSecret). Backup
 * codes are made and checked by TwoFactorBackupCodeService.
 */
class TotpService
{
    private const int CODE_LENGTH = 6;

    // RFC 6238 recommends a 160-bit (20-byte) secret. This is what the common
    // authenticator apps expect and keeps the enrolment QR comfortably scannable;
    // otphp's default (64 bytes) produces a needlessly dense code.
    private const int SECRET_BYTES = 20;

    public function __construct(
        private readonly CredentialEncryptor $encryptor,
    ) {
    }

    /**
     * Generate a fresh, unformatted base32 TOTP secret.
     */
    public function generateSecret(): string
    {
        return TOTP::generate(secretSize: self::SECRET_BYTES)->getSecret();
    }

    /**
     * Build the otpauth:// provisioning URI the authenticator app scans as a QR.
     */
    public function buildProvisioningUri(string $secret, string $accountName, string $issuer): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($accountName);
        $totp->setIssuer($issuer);

        return $totp->getProvisioningUri();
    }

    /**
     * Verify a 6-digit code against the secret, tolerating one period (±30s) of
     * clock drift so a code entered right on a boundary still validates.
     */
    public function verifyCode(string $secret, #[SensitiveParameter] string $code): bool
    {
        $code = $this->normalize($code);
        if ($code === '') {
            return false;
        }

        $totp = TOTP::createFromSecret($secret);
        $period = $totp->getPeriod();

        foreach ([0, -$period, $period] as $offset) {
            if ($totp->verify($code, time() + $offset)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells a TOTP code apart from a backup code without checking either.
     *
     * @param string $code The code as typed.
     *
     * @return bool Whether the input, spaces and dashes ignored, is exactly as many digits as a TOTP code has.
     */
    public function isShapedLikeCode(#[SensitiveParameter] string $code): bool
    {
        return preg_match(sprintf('/^\d{%d}$/', self::CODE_LENGTH), $this->normalize($code)) === 1;
    }

    public function encryptSecret(#[SensitiveParameter] string $secret): string
    {
        return $this->encryptor->encrypt($secret);
    }

    public function decryptSecret(string $ciphertext): string
    {
        return $this->encryptor->decrypt($ciphertext);
    }

    private function normalize(string $code): string
    {
        return preg_replace('/[\s\-]+/', '', $code) ?? '';
    }
}
