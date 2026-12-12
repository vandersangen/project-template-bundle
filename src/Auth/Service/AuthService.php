<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethod;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\AuthMailSenderInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

class AuthService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly JWTTokenManagerInterface $jwtManager,
        private readonly AuthMailSenderInterface $authMailSender,
        private readonly TotpService $totpService,
        private readonly TwoFactorChallengeService $challengeService,
        private readonly TwoFactorMethodRepository $twoFactorMethodRepository,
        private readonly TwoFactorSubjectService $subjectService,
    ) {
    }

    /**
     * Authenticate with e-mail + password.
     *
     * Returns a full {token, user} payload when 2FA is off, or a
     * {twoFactorRequired: true, challenge} payload when the account has 2FA
     * enabled — in which case the caller must complete {@see verifyTwoFactor}.
     * Returns null on invalid credentials.
     */
    public function login(string $email, #[SensitiveParameter] string $password): ?array
    {
        $user = $this->userService->findByEmail($email);

        if (!$user || !password_verify($password, (string) $user->getPassword())) {
            return null;
        }

        if ($this->findConfirmedTotpMethodOf($user) !== null) {
            return [
                'twoFactorRequired' => true,
                'challenge' => $this->challengeService->mint($user, TwoFactorPurpose::LOGIN),
            ];
        }

        return $this->issueToken($user);
    }

    /**
     * Complete a 2FA login: given the challenge from {@see login} and a TOTP
     * code (or a one-time backup code), return a full {token, user} payload, or
     * null if the challenge or code is invalid.
     */
    public function verifyTwoFactor(string $challenge, #[SensitiveParameter] string $code): ?array
    {
        $claim = $this->challengeService->resolve($challenge, TwoFactorPurpose::LOGIN);
        if ($claim === null) {
            return null;
        }

        $user = $this->subjectService->findSubject($claim->ownerType, $claim->ownerId);
        if (!$user instanceof User) {
            return null;
        }

        $method = $this->findConfirmedTotpMethodOf($user);
        if ($method === null || $method->getTotpSecret() === null) {
            return null;
        }

        $secret = $this->totpService->decryptSecret($method->getTotpSecret());
        if ($this->totpService->verifyCode($secret, $code)) {
            return $this->issueToken($user);
        }

        // Fall back to a one-time recovery code.
        $remaining = $this->totpService->consumeBackupCode($method->getBackupCodes() ?? [], $code);
        if ($remaining !== null) {
            $method->replaceBackupCodes($remaining);
            $this->twoFactorMethodRepository->save($method);

            return $this->issueToken($user);
        }

        return null;
    }

    private function findConfirmedTotpMethodOf(User $user): ?TwoFactorMethod
    {
        $method = $this->twoFactorMethodRepository->findMethodOf($user);

        if ($method === null || !$method->isConfirmed() || $method->getMethod() !== TwoFactorMethodType::TOTP) {
            return null;
        }

        return $method;
    }

    /**
     * @return array{token: string, user: array}
     */
    private function issueToken(User $user): array
    {
        return [
            'token' => $this->jwtManager->create($user),
            'user' => $user->toArray(),
        ];
    }

    public function register(string $email, string $password, string $firstName, string $lastName): ?array
    {
        $existingUser = $this->userService->findByEmail($email);
        if ($existingUser) {
            return null;
        }

        $user = $this->userService->createUser($email, $password, $firstName, $lastName);

        $token = $this->jwtManager->create($user);

        $this->authMailSender->sendWelcome($user);

        return [
            'token' => $token,
            'user' => $user->toArray(),
        ];
    }

    public function forgotPassword(string $email): ?string
    {
        $user = $this->userService->findByEmail($email);
        if (!$user) {
            return null;
        }

        $resetToken = $this->userService->generateResetToken($user);

        $this->authMailSender->sendPasswordReset($user, $resetToken);

        return $resetToken;
    }

    public function resetPassword(string $token, string $newPassword): bool
    {
        $user = $this->userService->findByResetToken($token);

        $success = $this->userService->resetPassword($token, $newPassword);

        if ($success && $user) {
            $this->authMailSender->sendPasswordResetConfirmation($user);
        }

        return $success;
    }
}
