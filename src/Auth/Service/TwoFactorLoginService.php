<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorChallengeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorLoginStep;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorSetupStart;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * The second step of a login after a valid password: asks for a code of the confirmed method, or, when the user type
 * requires two-factor and none is set up, has a method set up first. Both run on a challenge, never on a token.
 */
readonly class TwoFactorLoginService
{
    /**
     * @param TwoFactorPolicyService    $policyService    The mode of the account's user type.
     * @param TwoFactorSetupService     $setupService     Sets up methods and checks the second factor.
     * @param TwoFactorChallengeService $challengeService Mints and resolves the challenges.
     * @param TwoFactorSubjectService   $subjectService   Finds the account of a challenge.
     * @param EmailTwoFactorCodeService $emailCodeService Mails a login code.
     */
    public function __construct(
        private TwoFactorPolicyService $policyService,
        private TwoFactorSetupService $setupService,
        private TwoFactorChallengeService $challengeService,
        private TwoFactorSubjectService $subjectService,
        private EmailTwoFactorCodeService $emailCodeService,
    ) {
    }

    /**
     * Decides what a login needs after a valid password. For the method by mail the code is mailed now, unless a code
     * was mailed less than resend_after_seconds ago or the hourly limit is reached: then no new code is sent, and
     * the step says so, but the login still gets its challenge for an earlier code or a backup code.
     *
     * @param TwoFactorSubject $subject The account whose password was valid.
     *
     * @return TwoFactorLoginStep Complete, a code of the confirmed method, or a setup first.
     *
     * @throws UnknownTwoFactorUserTypeException When the account's user type is not configured.
     * @throws NoTwoFactorEmailAddressException  When the method by mail is confirmed but the account has no address.
     * @throws TwoFactorCodeNotSentException     When the mail with the code could not be sent.
     */
    public function startAfterPassword(TwoFactorSubject $subject): TwoFactorLoginStep
    {
        $mode = $this->policyService->modeFor($subject);

        if ($mode === TwoFactorMode::OFF) {
            return TwoFactorLoginStep::complete();
        }

        $method = $this->setupService->findConfirmedMethodOf($subject);

        if ($method !== null) {
            $codeSent = $method->getMethod() === TwoFactorMethodType::EMAIL
                ? $this->sendLoginCodeWhenAllowed($subject)
                : null;

            return TwoFactorLoginStep::codeRequired(
                $method->getMethod(),
                $this->challengeService->mint($subject, TwoFactorPurpose::LOGIN),
                $codeSent,
            );
        }

        if ($mode === TwoFactorMode::REQUIRED) {
            return TwoFactorLoginStep::setupRequired(
                $this->challengeService->mint($subject, TwoFactorPurpose::SETUP),
                $this->setupMethodsFor($subject),
            );
        }

        return TwoFactorLoginStep::complete();
    }

    /**
     * Completes a login with a TOTP code, a code by mail or a backup code; a used backup code is removed.
     *
     * @param string                  $challenge The login challenge.
     * @param string                  $code      The code as typed.
     * @param TwoFactorOwnerType|null $ownerType The owner type the caller signs in; a challenge of another type is
     *                                           refused before the code is checked, so no code is spent. Null
     *                                           accepts both.
     *
     * @return TwoFactorSubject|null The account that signed in, or null when the challenge or the code is invalid.
     */
    public function completeWithCode(
        string $challenge,
        #[SensitiveParameter] string $code,
        ?TwoFactorOwnerType $ownerType = null,
    ): ?TwoFactorSubject {
        $subject = $this->findSubjectOfChallenge($challenge, TwoFactorPurpose::LOGIN, $ownerType);

        if ($subject === null) {
            return null;
        }

        $method = $this->setupService->findConfirmedMethodOf($subject);

        if ($method === null || !$this->setupService->verifySecondFactor($subject, $method, $code)) {
            return null;
        }

        return $subject;
    }

    /**
     * Mails a new login code to the account of a login challenge.
     *
     * @param string                  $challenge The login challenge.
     * @param TwoFactorOwnerType|null $ownerType The owner type the caller signs in; a challenge of another type is
     *                                           invalid. Null accepts both.
     *
     * @throws InvalidTwoFactorChallengeException  When the challenge is invalid.
     * @throws NoEmailTwoFactorMethodException     When the account's confirmed method is not the method by mail.
     * @throws NoTwoFactorEmailAddressException    When the account has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the previous code is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function resendCode(string $challenge, ?TwoFactorOwnerType $ownerType = null): void
    {
        $subject = $this->findSubjectOfChallenge($challenge, TwoFactorPurpose::LOGIN, $ownerType)
            ?? throw new InvalidTwoFactorChallengeException();

        $this->sendLoginCodeByMail($subject);
    }

    /**
     * Mails a login code to an account whose confirmed method is the method by mail; a signed-in account needs one
     * to switch two-factor off.
     *
     * @param TwoFactorSubject $subject The account.
     *
     * @throws NoEmailTwoFactorMethodException     When the account's confirmed method is not the method by mail.
     * @throws NoTwoFactorEmailAddressException    When the account has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the previous code is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function sendLoginCodeByMail(TwoFactorSubject $subject): void
    {
        $method = $this->setupService->findConfirmedMethodOf($subject);

        if ($method === null || $method->getMethod() !== TwoFactorMethodType::EMAIL) {
            throw new NoEmailTwoFactorMethodException();
        }

        $this->emailCodeService->sendCode($subject, TwoFactorPurpose::LOGIN);
    }

    /**
     * Starts setting up a method for the account of a setup challenge.
     *
     * @param string                  $challenge The setup challenge.
     * @param TwoFactorMethodType     $method    The method to set up.
     * @param TwoFactorOwnerType|null $ownerType The owner type the caller signs in; a challenge of another type is
     *                                           invalid. Null accepts both.
     *
     * @return TwoFactorSetupStart What the account needs to confirm the setup.
     *
     * @throws InvalidTwoFactorChallengeException  When the challenge is invalid.
     * @throws TwoFactorNotAvailableException      When the user type has two-factor mode off.
     * @throws TwoFactorAlreadyEnabledException    When the account has a confirmed method.
     * @throws NoTwoFactorEmailAddressException    When the method by mail is set up for an account without an address.
     * @throws TwoFactorCodeResendTooSoonException When the previous setup code by mail is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function startSetupWithChallenge(
        string $challenge,
        TwoFactorMethodType $method,
        ?TwoFactorOwnerType $ownerType = null,
    ): TwoFactorSetupStart {
        $subject = $this->findSubjectOfChallenge($challenge, TwoFactorPurpose::SETUP, $ownerType)
            ?? throw new InvalidTwoFactorChallengeException();

        return $this->setupService->startSetup($subject, $method);
    }

    /**
     * Confirms the setup started with a setup challenge; the login is then complete.
     *
     * @param string                  $challenge The setup challenge.
     * @param string                  $code      A TOTP code, or the setup code from the mail.
     * @param TwoFactorOwnerType|null $ownerType The owner type the caller signs in; a challenge of another type is
     *                                           invalid before the code is checked, so nothing is confirmed. Null
     *                                           accepts both.
     *
     * @return array{subject: TwoFactorSubject, backupCodes: list<string>} The account and its plain backup codes.
     *
     * @throws InvalidTwoFactorChallengeException When the challenge is invalid.
     * @throws TwoFactorAlreadyEnabledException   When the account has a confirmed method.
     * @throws TwoFactorSetupNotStartedException  When no setup was started.
     * @throws InvalidTwoFactorCodeException      When the code is wrong.
     */
    public function confirmSetupWithChallenge(
        string $challenge,
        #[SensitiveParameter] string $code,
        ?TwoFactorOwnerType $ownerType = null,
    ): array {
        $subject = $this->findSubjectOfChallenge($challenge, TwoFactorPurpose::SETUP, $ownerType)
            ?? throw new InvalidTwoFactorChallengeException();

        $backupCodes = $this->setupService->confirmSetup($subject, $code);

        return ['subject' => $subject, 'backupCodes' => $backupCodes];
    }

    /**
     * Mails a login code unless a limit says no. The login goes on either way: a code mailed moments ago still
     * counts, and a backup code always works, so a limit reached by someone who knows the password never locks the
     * owner out.
     *
     * @param TwoFactorSubject $subject The account.
     *
     * @return bool Whether a new code was mailed.
     *
     * @throws NoTwoFactorEmailAddressException When the account has no mail address.
     * @throws TwoFactorCodeNotSentException    When the mail with the code could not be sent.
     */
    private function sendLoginCodeWhenAllowed(TwoFactorSubject $subject): bool
    {
        try {
            $this->emailCodeService->sendCode($subject, TwoFactorPurpose::LOGIN);
        } catch (TwoFactorCodeResendTooSoonException | TooManyTwoFactorCodesException) {
            return false;
        }

        return true;
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return list<TwoFactorMethodType> The methods the account can set up; the method by mail only with an address.
     */
    private function setupMethodsFor(TwoFactorSubject $subject): array
    {
        $email = $subject->getTwoFactorEmail();

        if ($email === null || $email === '') {
            return [TwoFactorMethodType::TOTP];
        }

        return [TwoFactorMethodType::TOTP, TwoFactorMethodType::EMAIL];
    }

    /**
     * @param string                  $challenge The challenge as handed back by the client.
     * @param TwoFactorPurpose        $purpose   The purpose the caller accepts.
     * @param TwoFactorOwnerType|null $ownerType The owner type the caller accepts, or null for both.
     *
     * @return TwoFactorSubject|null The account, or null when the challenge is invalid, of another owner type, or
     *                               its account is gone.
     */
    private function findSubjectOfChallenge(
        string $challenge,
        TwoFactorPurpose $purpose,
        ?TwoFactorOwnerType $ownerType,
    ): ?TwoFactorSubject {
        $claim = $this->challengeService->resolve($challenge, $purpose);

        if ($claim === null) {
            return null;
        }

        if ($ownerType !== null && $claim->ownerType !== $ownerType) {
            return null;
        }

        return $this->subjectService->findSubject($claim->ownerType, $claim->ownerId);
    }
}
