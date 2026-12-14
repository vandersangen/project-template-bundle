<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use OTPHP\TOTP;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * TOTP (RFC 6238) helper for opt-in two-factor authentication.
 *
 * Secrets are handled in plaintext here but are always stored encrypted at
 * rest via {@see CredentialEncryptor} (encryptSecret/decryptSecret). Backup
 * codes are made and checked by TwoFactorBackupCodeService.
 *
 * A code is accepted once: findTimeStepOfCode() gives the time step of the code, and the caller claims that step on the
 * setting (TwoFactorUserSettingRepository::claimTotpTimeStepOnce()), so a code, or one of an earlier step, does not
 * work a second time.
 */
class TotpService
{
    private const int CODE_LENGTH = 6;

    // RFC 6238 recommends a 160-bit (20-byte) secret. This is what the common
    // authenticator apps expect and keeps the enrolment QR comfortably scannable;
    // otphp's default (64 bytes) produces a needlessly dense code.
    private const int SECRET_BYTES = 20;

    /**
     * @param CredentialEncryptor $encryptor Encrypts the secret at rest.
     * @param ClockInterface      $clock     The current time; the system clock unless a test gives another.
     */
    public function __construct(
        private readonly CredentialEncryptor $encryptor,
        private readonly ClockInterface $clock = new NativeClock(),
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
     * Verify a 6-digit code against the secret, tolerating one period (±30s) of clock drift so a code entered right on
     * a boundary still validates.
     *
     * This does not stop a code from being used twice; a login or a confirmation uses findTimeStepOfCode() and claims
     * the step on the setting.
     *
     * @param string $secret The plain secret.
     * @param string $code   The code as typed.
     *
     * @return bool Whether the code belongs to the current period or the one before or after it.
     *
     * @deprecated Since 1.0, to be removed in 2.0: a code checked with it can be used again (no replay protection).
     *             Use findTimeStepOfCode() and claim the step with
     *             TwoFactorUserSettingRepository::claimTotpTimeStepOnce(), or let
     *             TwoFactorSetupService::verifySecondFactor() check the second factor.
     */
    public function verifyCode(string $secret, #[SensitiveParameter] string $code): bool
    {
        return $this->findTimeStepOfCode($secret, $code) !== null;
    }

    /**
     * Finds the time step a code belongs to, tolerating one period (±30s) of clock drift.
     *
     * @param string $secret The plain secret.
     * @param string $code   The code as typed.
     *
     * @return int|null The time step (periods since the epoch of the code) of the current period, the one before or the
     *                  one after it whose code this is, or null when it is none of them.
     */
    public function findTimeStepOfCode(string $secret, #[SensitiveParameter] string $code): ?int
    {
        $code = $this->normalize($code);

        if ($code === '') {
            return null;
        }

        $totp = TOTP::createFromSecret($secret);
        $period = $totp->getPeriod();
        $now = $this->clock->now()->getTimestamp();

        foreach ([0, -$period, $period] as $offset) {
            if ($totp->verify($code, $now + $offset)) {
                return intdiv($now + $offset - $totp->getEpoch(), $period);
            }
        }

        return null;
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
