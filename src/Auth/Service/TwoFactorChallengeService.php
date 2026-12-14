<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Symfony\Component\Clock\ClockInterface;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorChallengeClaim;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * Issues and validates the short-lived challenge that carries an account between two steps of a stateless flow:
 * from the password to the second factor (purpose login), or through setting up a method (purpose setup).
 *
 * The challenge is an encrypted (and therefore tamper-proof, thanks to the secretbox MAC) blob carrying only the
 * owner, the purpose and an expiry. It is NOT a JWT and carries no roles, so it can never be used as an API access
 * token, and a challenge of one purpose is never accepted for the other.
 */
class TwoFactorChallengeService
{
    private const int LOGIN_TTL_SECONDS = 300;
    private const int SETUP_TTL_SECONDS = 900;

    /**
     * @param CredentialEncryptor $encryptor Encrypts and authenticates the payload.
     * @param ClockInterface      $clock     The current time.
     */
    public function __construct(
        private readonly CredentialEncryptor $encryptor,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param TwoFactorSubject $subject The account the challenge is for.
     * @param TwoFactorPurpose $purpose What the challenge is for; it sets how long the challenge lives.
     *
     * @return string The challenge.
     */
    public function mint(TwoFactorSubject $subject, TwoFactorPurpose $purpose): string
    {
        $payload = json_encode([
            'uid' => $subject->getId(),
            'own' => $subject->getTwoFactorOwnerType()->value,
            'pur' => $purpose->value,
            'exp' => $this->clock->now()->getTimestamp() + $this->ttlSecondsOf($purpose),
        ], JSON_THROW_ON_ERROR);

        return $this->encryptor->encrypt($payload);
    }

    /**
     * @param string           $challenge The challenge as handed back by the client.
     * @param TwoFactorPurpose $purpose   The purpose the caller accepts.
     *
     * @return TwoFactorChallengeClaim|null The owner, or null when the challenge is invalid, tampered with, expired,
     *                                      or of another purpose.
     */
    public function resolve(string $challenge, TwoFactorPurpose $purpose): ?TwoFactorChallengeClaim
    {
        try {
            $payload = json_decode($this->encryptor->decrypt($challenge), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($payload) || !isset($payload['uid'], $payload['own'], $payload['pur'], $payload['exp'])) {
            return null;
        }

        if ($payload['pur'] !== $purpose->value) {
            return null;
        }

        if (!is_int($payload['exp']) || $payload['exp'] < $this->clock->now()->getTimestamp()) {
            return null;
        }

        $ownerType = is_string($payload['own']) ? TwoFactorOwnerType::tryFrom($payload['own']) : null;

        if ($ownerType === null || !is_int($payload['uid'])) {
            return null;
        }

        return new TwoFactorChallengeClaim($ownerType, $payload['uid']);
    }

    /**
     * @param TwoFactorPurpose $purpose What the challenge is for.
     *
     * @return int How many seconds a challenge of that purpose lives.
     */
    private function ttlSecondsOf(TwoFactorPurpose $purpose): int
    {
        // Confirming an action and switching off have no challenge (the account is signed in); they get the shortest
        // life anyway.
        return match ($purpose) {
            TwoFactorPurpose::LOGIN,
            TwoFactorPurpose::CONFIRM_ACTION,
            TwoFactorPurpose::DISABLE => self::LOGIN_TTL_SECONDS,
            TwoFactorPurpose::SETUP => self::SETUP_TTL_SECONDS,
        };
    }
}
