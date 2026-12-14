<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Doctrine\ORM\EntityManagerInterface;
use SensitiveParameter;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorLoginStepType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorChallengeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorMethodAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\AuthMailSenderInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorLoginStep;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorSetupStart;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

class AuthService
{
    /**
     * @param UserService              $userService           Finds and creates users.
     * @param JWTTokenManagerInterface $jwtManager            Issues the tokens.
     * @param AuthMailSenderInterface  $authMailSender        Sends the account mails.
     * @param TwoFactorLoginService    $twoFactorLoginService The second step of a login.
     * @param EntityManagerInterface   $entityManager         Creates a user and decides its step in one transaction.
     */
    public function __construct(
        private readonly UserService $userService,
        private readonly JWTTokenManagerInterface $jwtManager,
        private readonly AuthMailSenderInterface $authMailSender,
        private readonly TwoFactorLoginService $twoFactorLoginService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Authenticates with an address and a password.
     *
     * @param string $email    The address.
     * @param string $password The password.
     *
     * @return array<string, mixed>|null A {token, user} payload when the password is enough; {twoFactorRequired,
     *                                   method, challenge} when a code is needed (see verifyTwoFactor);
     *                                   {twoFactorSetupRequired, challenge, methods} when a method must be set up
     *                                   first (see startTwoFactorSetup); null on invalid credentials.
     *
     * @throws UnknownTwoFactorUserTypeException   When the user's type is not configured.
     * @throws NoTwoFactorMethodAvailableException When the user's type requires a setup but no method can be set up.
     */
    public function login(string $email, #[SensitiveParameter] string $password): ?array
    {
        $user = $this->userService->findByEmail($email);

        if (!$user || !password_verify($password, (string) $user->getPassword())) {
            return null;
        }

        return $this->payloadOfStep($user, $this->twoFactorLoginService->startAfterPassword($user));
    }

    /**
     * Completes a login with the challenge from login() and a TOTP code, a code by mail, or a one-time backup code.
     *
     * @param string      $challenge The login challenge.
     * @param string      $code      The code as typed.
     * @param string|null $clientIp  The IP of the client: the attempts count per user and address. Null counts them
     *                               per user, so one address could lock the owner out; pass it.
     *
     * @return array{token: string, user: array<string, mixed>}|null The token payload, or null when the challenge
     *         or the code is invalid.
     *
     * @throws TooManyTwoFactorAttemptsException When the user has no attempts left from this address; the code is not
     *                                           checked.
     */
    public function verifyTwoFactor(
        string $challenge,
        #[SensitiveParameter] string $code,
        ?string $clientIp = null,
    ): ?array {
        $subject = $this->twoFactorLoginService->completeWithCode(
            $challenge,
            $code,
            TwoFactorOwnerType::USER,
            $clientIp,
        );

        if (!$subject instanceof User) {
            return null;
        }

        return $this->issueToken($subject);
    }

    /**
     * Mails a new login code for the login challenge.
     *
     * @param string $challenge The login challenge.
     *
     * @throws InvalidTwoFactorChallengeException  When the challenge is invalid.
     * @throws NoEmailTwoFactorMethodException     When the user's confirmed method is not the method by mail.
     * @throws NoTwoFactorEmailAddressException    When the user has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the previous code is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the user got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function resendTwoFactorCode(string $challenge): void
    {
        $this->twoFactorLoginService->resendCode($challenge, TwoFactorOwnerType::USER);
    }

    /**
     * Starts setting up a method with the setup challenge from login().
     *
     * @param string              $challenge The setup challenge.
     * @param TwoFactorMethodType $method    The method to set up.
     *
     * @return TwoFactorSetupStart What the user needs to confirm the setup.
     *
     * @throws InvalidTwoFactorChallengeException  When the challenge is invalid.
     * @throws TwoFactorNotAvailableException      When the user type has two-factor mode off.
     * @throws TwoFactorAlreadyEnabledException    When the user has a confirmed method.
     * @throws NoTwoFactorEmailAddressException    When the method by mail is set up for a user without an address.
     * @throws TwoFactorCodeResendTooSoonException When the previous setup code by mail is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the user got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function startTwoFactorSetup(string $challenge, TwoFactorMethodType $method): TwoFactorSetupStart
    {
        return $this->twoFactorLoginService->startSetupWithChallenge(
            $challenge,
            $method,
            TwoFactorOwnerType::USER,
        );
    }

    /**
     * Confirms the setup started with the setup challenge, which completes the login.
     *
     * @param string $challenge The setup challenge.
     * @param string $code      A TOTP code, or the setup code from the mail.
     *
     * @return array{token: string, user: array<string, mixed>, backupCodes: list<string>}|null The token payload
     *         with the plain backup codes, handed out only now; null when the challenge is not of a user.
     *
     * @throws InvalidTwoFactorChallengeException When the challenge is invalid.
     * @throws TwoFactorAlreadyEnabledException   When the user has a confirmed method.
     * @throws TwoFactorSetupNotStartedException  When no setup was started.
     * @throws InvalidTwoFactorCodeException      When the code is wrong.
     */
    public function confirmTwoFactorSetup(string $challenge, #[SensitiveParameter] string $code): ?array
    {
        $confirmed = $this->twoFactorLoginService->confirmSetupWithChallenge(
            $challenge,
            $code,
            TwoFactorOwnerType::USER,
        );

        if (!$confirmed['subject'] instanceof User) {
            return null;
        }

        return [...$this->issueToken($confirmed['subject']), 'backupCodes' => $confirmed['backupCodes']];
    }

    /**
     * @param User               $user The user whose password was valid.
     * @param TwoFactorLoginStep $step What the login needs now.
     *
     * @return array<string, mixed> The JSON payload of the step.
     */
    private function payloadOfStep(User $user, TwoFactorLoginStep $step): array
    {
        return match ($step->type) {
            TwoFactorLoginStepType::COMPLETE => $this->issueToken($user),
            TwoFactorLoginStepType::CODE_REQUIRED => $this->codeRequiredPayload($step),
            TwoFactorLoginStepType::SETUP_REQUIRED => [
                'twoFactorSetupRequired' => true,
                'challenge' => $step->challenge,
                'methods' => array_map(
                    static fn (TwoFactorMethodType $method): string => $method->value,
                    $step->setupMethods,
                ),
            ],
        };
    }

    /**
     * @param TwoFactorLoginStep $step The step that asks for a code.
     *
     * @return array<string, mixed> The JSON payload; `codeSent` only for the method by mail.
     */
    private function codeRequiredPayload(TwoFactorLoginStep $step): array
    {
        $payload = [
            'twoFactorRequired' => true,
            'method' => $step->method?->value,
            'challenge' => $step->challenge,
        ];

        if ($step->codeSent !== null) {
            $payload['codeSent'] = $step->codeSent;
        }

        return $payload;
    }

    /**
     * @param User $user The user that signed in.
     *
     * @return array{token: string, user: array<string, mixed>}
     */
    private function issueToken(User $user): array
    {
        return [
            'token' => $this->jwtManager->create($user),
            'user' => $user->toArray(),
        ];
    }

    /**
     * Creates a user and signs it in, as login() would after a valid password: a user type that requires two-factor
     * gets the setup step instead of a token. The user is created and its step decided in one transaction, so a user
     * type that is not configured leaves no user behind.
     *
     * @param string $email     The address.
     * @param string $password  The password.
     * @param string $firstName The first name.
     * @param string $lastName  The last name.
     *
     * @return array<string, mixed>|null A {token, user} payload, or {twoFactorSetupRequired, challenge, methods};
     *                                   null when the address exists already.
     *
     * @throws UnknownTwoFactorUserTypeException   When the user's type is not configured; the user is then not
     *                                             created.
     * @throws NoTwoFactorMethodAvailableException When the user's type requires a setup but no method can be set up;
     *                                             the user is then not created.
     * @throws Throwable                           When the transaction fails; it is then rolled back and the entity
     *                                             manager closed.
     */
    public function register(
        string $email,
        #[SensitiveParameter] string $password,
        string $firstName,
        string $lastName,
    ): ?array {
        $existingUser = $this->userService->findByEmail($email);

        if ($existingUser) {
            return null;
        }

        $this->entityManager->beginTransaction();

        try {
            $created = $this->createUserWithLoginStep($email, $password, $firstName, $lastName);
            $this->entityManager->commit();
        } catch (Throwable $exception) {
            $this->rollBackAndClose();

            throw $exception;
        }

        $payload = $this->payloadOfStep($created['user'], $created['step']);
        $this->authMailSender->sendWelcome($created['user']);

        return $payload;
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

    /**
     * Creates the user and decides its login step; runs inside the transaction of register().
     *
     * @param string $email     The address.
     * @param string $password  The password.
     * @param string $firstName The first name.
     * @param string $lastName  The last name.
     *
     * @return array{user: User, step: TwoFactorLoginStep} The new user and what its login needs.
     *
     * @throws UnknownTwoFactorUserTypeException   When the user's type is not configured.
     * @throws NoTwoFactorMethodAvailableException When the user's type requires a setup but no method can be set up.
     */
    private function createUserWithLoginStep(
        string $email,
        #[SensitiveParameter] string $password,
        string $firstName,
        string $lastName,
    ): array {
        $user = $this->userService->createUser($email, $password, $firstName, $lastName);

        return ['user' => $user, 'step' => $this->twoFactorLoginService->startAfterPassword($user)];
    }

    /**
     * Rolls back the transaction of register() when it is still open, and closes the entity manager: what the
     * work changed in memory (a persisted or changed entity) is not rolled back with it, and must not be written by a
     * later flush.
     */
    private function rollBackAndClose(): void
    {
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->rollback();
        }

        $this->entityManager->close();
    }
}
