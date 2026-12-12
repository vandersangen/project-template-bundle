<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use SensitiveParameter;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethod;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorSetupStart;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Sets up, confirms and switches off the two-factor method of an account.
 *
 * A setup is a two-step handshake: startSetup() stores an unconfirmed method (and mails a code for the method by
 * mail), and confirmSetup() switches it on once the account proves it can produce a valid code. Only then are the
 * one-time backup codes handed out, exactly once.
 */
readonly class TwoFactorSetupService
{
    /**
     * @param TwoFactorMethodRepository $methodRepository The methods.
     * @param TotpService               $totpService      Secrets, TOTP codes and backup codes.
     * @param EmailTwoFactorCodeService $emailCodeService Codes by mail.
     * @param TwoFactorResetService     $resetService     Removes a method and its codes.
     * @param TwoFactorPolicyService    $policyService    The mode of the account's user type.
     * @param string                    $issuer           The issuer name shown in an authenticator app.
     */
    public function __construct(
        private TwoFactorMethodRepository $methodRepository,
        private TotpService $totpService,
        private EmailTwoFactorCodeService $emailCodeService,
        private TwoFactorResetService $resetService,
        private TwoFactorPolicyService $policyService,
        private string $issuer,
    ) {
    }

    /**
     * Starts setting up a method; a setup that was started but not confirmed is replaced.
     *
     * @param TwoFactorSubject    $subject The account.
     * @param TwoFactorMethodType $method  The method to set up.
     *
     * @return TwoFactorSetupStart What the account needs to confirm the setup.
     *
     * @throws TwoFactorNotAvailableException     When the account's user type has two-factor mode off.
     * @throws UnknownTwoFactorUserTypeException   When the account's user type is not configured.
     * @throws TwoFactorAlreadyEnabledException    When the account has a confirmed method.
     * @throws NoTwoFactorEmailAddressException    When a method by mail is set up for an account without an address.
     * @throws TwoFactorCodeResendTooSoonException When the previous setup code by mail is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function startSetup(TwoFactorSubject $subject, TwoFactorMethodType $method): TwoFactorSetupStart
    {
        // With mode off a login never asks for the method, so setting one up would only suggest a protection.
        if ($this->policyService->modeFor($subject) === TwoFactorMode::OFF) {
            throw new TwoFactorNotAvailableException();
        }

        $existingMethod = $this->methodRepository->findMethodOf($subject);

        if ($existingMethod !== null && $existingMethod->isConfirmed()) {
            throw new TwoFactorAlreadyEnabledException();
        }

        if ($method === TwoFactorMethodType::EMAIL) {
            $this->emailCodeService->sendCode($subject, TwoFactorPurpose::SETUP);
        }

        if ($existingMethod !== null) {
            $this->methodRepository->remove($existingMethod);
        }

        $newMethod = new TwoFactorMethod($subject, $method);

        if ($method === TwoFactorMethodType::EMAIL) {
            $this->methodRepository->save($newMethod);

            return new TwoFactorSetupStart($method, null, null);
        }

        $secret = $this->totpService->generateSecret();
        $newMethod->setTotpSecret($this->totpService->encryptSecret($secret));
        $this->methodRepository->save($newMethod);

        $otpauthUri = $this->totpService->buildProvisioningUri(
            $secret,
            $subject->getTwoFactorAccountName(),
            $this->issuer,
        );

        return new TwoFactorSetupStart($method, $secret, $otpauthUri);
    }

    /**
     * Confirms the started setup with a code of the method and switches it on.
     *
     * @param TwoFactorSubject $subject The account.
     * @param string           $code    A TOTP code, or the setup code from the mail.
     *
     * @return list<string> The plain backup codes, handed out only now; only their hashes are stored.
     *
     * @throws TwoFactorAlreadyEnabledException  When the account has a confirmed method.
     * @throws TwoFactorSetupNotStartedException When no setup was started.
     * @throws InvalidTwoFactorCodeException     When the code is wrong.
     */
    public function confirmSetup(TwoFactorSubject $subject, #[SensitiveParameter] string $code): array
    {
        $method = $this->methodRepository->findMethodOf($subject);

        if ($method === null) {
            throw new TwoFactorSetupNotStartedException();
        }

        if ($method->isConfirmed()) {
            throw new TwoFactorAlreadyEnabledException();
        }

        if (!$this->isValidSetupCode($subject, $method, $code)) {
            throw new InvalidTwoFactorCodeException();
        }

        $backupCodes = $this->totpService->generateBackupCodes();
        $method->confirm($backupCodes['hashed']);
        $this->methodRepository->save($method);

        return $backupCodes['plain'];
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return TwoFactorMethod|null The confirmed method of the account, or null when two-factor is off.
     */
    public function findConfirmedMethodOf(TwoFactorSubject $subject): ?TwoFactorMethod
    {
        $method = $this->methodRepository->findMethodOf($subject);

        return $method !== null && $method->isConfirmed() ? $method : null;
    }

    /**
     * Switches two-factor off with a valid code, so a stolen but still signed-in session cannot do it silently.
     *
     * Accepted are a TOTP code for an authenticator app, a fresh login code by mail for the method by mail, or for
     * either an unused backup code.
     *
     * @param TwoFactorSubject $subject The account.
     * @param string           $code    The code as typed.
     *
     * @return bool Whether the code was valid and the method is removed; false too when no method is confirmed.
     */
    public function disable(TwoFactorSubject $subject, #[SensitiveParameter] string $code): bool
    {
        $method = $this->findConfirmedMethodOf($subject);

        if ($method === null) {
            return false;
        }

        if (!$this->verifySecondFactor($subject, $method, $code)) {
            return false;
        }

        $this->resetService->resetTwoFactorOf($subject);

        return true;
    }

    /**
     * Checks the second factor of a confirmed method: a code of the method, or an unused backup code, which is then
     * used up. A backup code is used up with a conditional update, so of parallel requests with it only one succeeds.
     *
     * Which of the two is decided by the shape of the input: exactly as many digits as a code of the method has is a
     * code of the method, anything else a backup code. So a backup code never costs an attempt on a code by mail.
     *
     * @param TwoFactorSubject $subject The account.
     * @param TwoFactorMethod  $method  The confirmed method of the account.
     * @param string           $code    The code as typed.
     *
     * @return bool Whether the code proves the second factor.
     */
    public function verifySecondFactor(
        TwoFactorSubject $subject,
        TwoFactorMethod $method,
        #[SensitiveParameter] string $code,
    ): bool {
        if ($this->isShapedLikeMethodCode($method, $code)) {
            return $this->isValidMethodCode($subject, $method, $code);
        }

        $backupCodes = $method->getBackupCodes() ?? [];
        $remainingBackupCodes = $this->totpService->consumeBackupCode($backupCodes, $code);

        if ($remainingBackupCodes === null) {
            return false;
        }

        if (!$this->methodRepository->replaceBackupCodesOnce($method, $backupCodes, $remainingBackupCodes)) {
            return false;
        }

        $method->replaceBackupCodes($remainingBackupCodes);

        return true;
    }

    /**
     * @param TwoFactorMethod $method The method.
     * @param string          $code   The code as typed.
     *
     * @return bool Whether the input has the shape of a code of the method rather than of a backup code.
     */
    private function isShapedLikeMethodCode(TwoFactorMethod $method, #[SensitiveParameter] string $code): bool
    {
        return match ($method->getMethod()) {
            TwoFactorMethodType::EMAIL => $this->emailCodeService->isShapedLikeCode($code),
            TwoFactorMethodType::TOTP => $this->totpService->isShapedLikeCode($code),
        };
    }

    /**
     * @param TwoFactorSubject $subject The account.
     * @param TwoFactorMethod  $method  The unconfirmed method.
     * @param string           $code    The code as typed.
     *
     * @return bool Whether the code confirms the method.
     *
     * @throws TwoFactorSetupNotStartedException When a TOTP method has no secret.
     */
    private function isValidSetupCode(
        TwoFactorSubject $subject,
        TwoFactorMethod $method,
        #[SensitiveParameter] string $code,
    ): bool {
        if ($method->getMethod() === TwoFactorMethodType::EMAIL) {
            return $this->emailCodeService->verifyCode($subject, TwoFactorPurpose::SETUP, $code);
        }

        $encryptedSecret = $method->getTotpSecret();

        if ($encryptedSecret === null) {
            throw new TwoFactorSetupNotStartedException();
        }

        return $this->totpService->verifyCode($this->totpService->decryptSecret($encryptedSecret), $code);
    }

    /**
     * @param TwoFactorSubject $subject The account.
     * @param TwoFactorMethod  $method  The confirmed method.
     * @param string           $code    The code as typed.
     *
     * @return bool Whether the code is a valid TOTP code, or a valid login code by mail, of the method.
     */
    private function isValidMethodCode(
        TwoFactorSubject $subject,
        TwoFactorMethod $method,
        #[SensitiveParameter] string $code,
    ): bool {
        if ($method->getMethod() === TwoFactorMethodType::EMAIL) {
            return $this->emailCodeService->verifyCode($subject, TwoFactorPurpose::LOGIN, $code);
        }

        $encryptedSecret = $method->getTotpSecret();

        if ($encryptedSecret === null) {
            return false;
        }

        return $this->totpService->verifyCode($this->totpService->decryptSecret($encryptedSecret), $code);
    }
}
