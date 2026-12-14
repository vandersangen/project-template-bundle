<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Doctrine\ORM\EntityManagerInterface;
use SensitiveParameter;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoEmailTwoFactorMethodException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorAlreadyEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorMethodNotAllowedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorMethodTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUserSettingRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorSetupStart;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Sets up, confirms and switches off the two-factor setting of an account.
 *
 * A setup is a two-step handshake: startSetup() stores an unconfirmed setting (and mails a code for the method by
 * mail), and confirmSetup() switches it on once the account proves it can produce a valid code. Only then are the
 * one-time backup codes handed out, exactly once.
 */
readonly class TwoFactorSetupService
{
    /**
     * @param TwoFactorUserSettingRepository $settingRepository     The settings.
     * @param TwoFactorMethodTypeRepository  $methodTypeRepository  The method types.
     * @param TwoFactorBackupCodeService     $backupCodeService     The backup codes.
     * @param TotpService                    $totpService           Secrets and TOTP codes.
     * @param EmailTwoFactorCodeService      $emailCodeService      Codes by mail.
     * @param TwoFactorResetService          $resetService          Removes a setting and its codes.
     * @param TwoFactorPolicyService         $policyService         The mode and methods of the account's user type.
     * @param TwoFactorAttemptLimiterService $attemptLimiterService Limits the attempts at a second factor.
     * @param EntityManagerInterface         $entityManager         Confirms a setting and stores its backup codes in
     *                                                              one transaction.
     * @param string                         $issuer                The issuer name shown in an authenticator app.
     */
    public function __construct(
        private TwoFactorUserSettingRepository $settingRepository,
        private TwoFactorMethodTypeRepository $methodTypeRepository,
        private TwoFactorBackupCodeService $backupCodeService,
        private TotpService $totpService,
        private EmailTwoFactorCodeService $emailCodeService,
        private TwoFactorResetService $resetService,
        private TwoFactorPolicyService $policyService,
        private TwoFactorAttemptLimiterService $attemptLimiterService,
        private EntityManagerInterface $entityManager,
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
     * @throws TwoFactorMethodNotAllowedException  When the project or the account's user type does not allow it.
     * @throws UnknownTwoFactorUserTypeException   When the account's user type is not configured.
     * @throws TwoFactorAlreadyEnabledException    When the account has a confirmed method.
     * @throws NoTwoFactorEmailAddressException    When a method by mail is set up for an account without an address.
     * @throws TwoFactorCodeResendTooSoonException When the previous setup code by mail is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     * @throws UnknownTwoFactorMethodTypeException When the method type is missing from two_factor_method_types.
     */
    public function startSetup(TwoFactorSubject $subject, TwoFactorMethodType $method): TwoFactorSetupStart
    {
        // With mode off a login never asks for the method, so setting one up would only suggest a protection.
        if ($this->policyService->modeFor($subject) === TwoFactorMode::OFF) {
            throw new TwoFactorNotAvailableException();
        }

        if (!$this->policyService->allowsMethodFor($subject, $method)) {
            throw new TwoFactorMethodNotAllowedException();
        }

        $existingSetting = $this->settingRepository->findSettingOf($subject);

        if ($existingSetting !== null && $existingSetting->isConfirmed()) {
            throw new TwoFactorAlreadyEnabledException();
        }

        $methodType = $this->methodTypeRepository->getTypeByCid($method);

        if ($method === TwoFactorMethodType::EMAIL) {
            $this->emailCodeService->sendCode($subject, TwoFactorPurpose::SETUP);
        }

        if ($existingSetting !== null) {
            $this->settingRepository->remove($existingSetting);
        }

        $newSetting = new TwoFactorUserSetting($subject, $methodType);

        if ($method === TwoFactorMethodType::EMAIL) {
            $this->settingRepository->save($newSetting);

            return new TwoFactorSetupStart($method, null, null);
        }

        $secret = $this->totpService->generateSecret();
        $newSetting->setTotpSecret($this->totpService->encryptSecret($secret));
        $this->settingRepository->save($newSetting);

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
     * @throws Throwable                         When storing fails; the transaction is then rolled back and the entity
     *                                           manager closed.
     */
    public function confirmSetup(TwoFactorSubject $subject, #[SensitiveParameter] string $code): array
    {
        $setting = $this->settingRepository->findSettingOf($subject);

        if ($setting === null) {
            throw new TwoFactorSetupNotStartedException();
        }

        if ($setting->isConfirmed()) {
            throw new TwoFactorAlreadyEnabledException();
        }

        if (!$this->isValidSetupCode($subject, $setting, $code)) {
            throw new InvalidTwoFactorCodeException();
        }

        $this->entityManager->beginTransaction();

        try {
            $backupCodes = $this->confirmWithNewBackupCodes($setting);
            $this->entityManager->commit();
        } catch (Throwable $exception) {
            $this->rollBackAndClose();

            throw $exception;
        }

        return $backupCodes;
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return TwoFactorUserSetting|null The confirmed setting of the account, or null when two-factor is off.
     */
    public function findConfirmedSettingOf(TwoFactorSubject $subject): ?TwoFactorUserSetting
    {
        $setting = $this->settingRepository->findSettingOf($subject);

        return $setting !== null && $setting->isConfirmed() ? $setting : null;
    }

    /**
     * Switches two-factor off with a valid code, so a stolen but still signed-in session cannot do it silently.
     *
     * Accepted are a TOTP code for an authenticator app, a code from sendDisableCode() for the method by mail (not a
     * login code), or for either an unused backup code.
     *
     * @param TwoFactorSubject $subject The account.
     * @param string           $code    The code as typed.
     *
     * @return bool Whether the code was valid and the method is removed; false too when no method is confirmed.
     *
     * @throws TooManyTwoFactorAttemptsException When the account has no attempts left; the code is not checked.
     */
    public function disable(TwoFactorSubject $subject, #[SensitiveParameter] string $code): bool
    {
        $setting = $this->findConfirmedSettingOf($subject);

        if ($setting === null) {
            return false;
        }

        if (!$this->verifySecondFactor($subject, $setting, $code, TwoFactorPurpose::DISABLE)) {
            return false;
        }

        $this->resetService->resetTwoFactorOf($subject);

        return true;
    }

    /**
     * Mails a code to switch two-factor off to an account whose confirmed method is the method by mail.
     *
     * @param TwoFactorSubject $subject The signed-in account.
     *
     * @throws NoEmailTwoFactorMethodException     When the account's confirmed method is not the method by mail.
     * @throws NoTwoFactorEmailAddressException    When the account has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the previous code to switch off is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     */
    public function sendDisableCode(TwoFactorSubject $subject): void
    {
        $setting = $this->findConfirmedSettingOf($subject);

        if ($setting === null || $setting->getMethod() !== TwoFactorMethodType::EMAIL) {
            throw new NoEmailTwoFactorMethodException();
        }

        $this->emailCodeService->sendCode($subject, TwoFactorPurpose::DISABLE);
    }

    /**
     * Checks the second factor of a confirmed setting: a code of its method, or an unused backup code, which is then
     * used up (TwoFactorBackupCodeService::useBackupCode(): of parallel requests with it only one succeeds).
     *
     * Which of the two is decided by the shape of the input: exactly as many digits as a code of the method has is a
     * code of the method, anything else a backup code. So a backup code never costs an attempt on a code by mail.
     *
     * A TOTP code is accepted once: its time step is claimed on the setting, and a code of that step or an earlier one
     * is refused afterwards (isUnusedTotpCode()).
     *
     * Every call counts as an attempt (verify_limit, TwoFactorAttemptLimiterService) before the code is looked at; a
     * right code starts the count again. At a login the attempts count per account and client IP, so codes guessed
     * from one address do not lock the owner out on another; for a signed-in account they count per account.
     *
     * @param TwoFactorSubject     $subject         The account.
     * @param TwoFactorUserSetting $setting         The confirmed setting of the account.
     * @param string               $code            The code as typed.
     * @param TwoFactorPurpose     $mailCodePurpose For the method by mail: the purpose the mailed code must have
     *                                              (login, disable, or confirm_action for an action).
     * @param string|null          $clientIp        At a login, the IP of the client; null for a signed-in account.
     * @param string|null          $mailCodeContext For the method by mail: what the mailed code must be bound to (the
     *                                              action it confirms), or null.
     *
     * @return bool Whether the code proves the second factor.
     *
     * @throws TooManyTwoFactorAttemptsException When there are no attempts left; the code is not checked.
     */
    public function verifySecondFactor(
        TwoFactorSubject $subject,
        TwoFactorUserSetting $setting,
        #[SensitiveParameter] string $code,
        TwoFactorPurpose $mailCodePurpose,
        ?string $clientIp = null,
        ?string $mailCodeContext = null,
    ): bool {
        $this->attemptLimiterService->claimAttemptOf($subject, $clientIp);

        $isValid = $this->isShapedLikeMethodCode($setting, $code)
            ? $this->isValidMethodCode($subject, $setting, $code, $mailCodePurpose, $mailCodeContext)
            : $this->backupCodeService->useBackupCode($setting, $code);

        if ($isValid) {
            $this->attemptLimiterService->resetAttemptsOf($subject, $clientIp);
        }

        return $isValid;
    }

    /**
     * Confirms the setting and replaces its backup codes; runs inside the transaction of confirmSetup().
     *
     * @param TwoFactorUserSetting $setting The setting whose setup code was valid.
     *
     * @return list<string> The plain backup codes.
     */
    private function confirmWithNewBackupCodes(TwoFactorUserSetting $setting): array
    {
        $setting->confirm();
        $this->settingRepository->save($setting);

        return $this->backupCodeService->replaceBackupCodesOf($setting);
    }

    /**
     * Rolls back the transaction of confirmSetup() when it is still open, and closes the entity manager: what the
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

    /**
     * @param TwoFactorUserSetting $setting The setting.
     * @param string               $code    The code as typed.
     *
     * @return bool Whether the input has the shape of a code of the method rather than of a backup code.
     */
    private function isShapedLikeMethodCode(TwoFactorUserSetting $setting, #[SensitiveParameter] string $code): bool
    {
        return match ($setting->getMethod()) {
            TwoFactorMethodType::EMAIL => $this->emailCodeService->isShapedLikeCode($code),
            TwoFactorMethodType::TOTP => $this->totpService->isShapedLikeCode($code),
        };
    }

    /**
     * @param TwoFactorSubject     $subject The account.
     * @param TwoFactorUserSetting $setting The unconfirmed setting.
     * @param string               $code    The code as typed.
     *
     * @return bool Whether the code confirms the setting.
     *
     * @throws TwoFactorSetupNotStartedException When a TOTP setting has no secret.
     */
    private function isValidSetupCode(
        TwoFactorSubject $subject,
        TwoFactorUserSetting $setting,
        #[SensitiveParameter] string $code,
    ): bool {
        if ($setting->getMethod() === TwoFactorMethodType::EMAIL) {
            return $this->emailCodeService->verifyCode($subject, TwoFactorPurpose::SETUP, $code);
        }

        if ($setting->getTotpSecret() === null) {
            throw new TwoFactorSetupNotStartedException();
        }

        return $this->isUnusedTotpCode($setting, $code);
    }

    /**
     * @param TwoFactorSubject     $subject         The account.
     * @param TwoFactorUserSetting $setting         The confirmed setting.
     * @param string               $code            The code as typed.
     * @param TwoFactorPurpose     $mailCodePurpose The purpose a code by mail must have.
     * @param string|null          $mailCodeContext What a code by mail must be bound to, or null.
     *
     * @return bool Whether the code is a valid TOTP code, or a valid code by mail of that purpose and context, of the
     *              setting.
     */
    private function isValidMethodCode(
        TwoFactorSubject $subject,
        TwoFactorUserSetting $setting,
        #[SensitiveParameter] string $code,
        TwoFactorPurpose $mailCodePurpose,
        ?string $mailCodeContext,
    ): bool {
        if ($setting->getMethod() === TwoFactorMethodType::EMAIL) {
            return $this->emailCodeService->verifyCode($subject, $mailCodePurpose, $code, $mailCodeContext);
        }

        return $this->isUnusedTotpCode($setting, $code);
    }

    /**
     * Checks a TOTP code and claims its time step on the setting, so the code, and every code of an earlier step, is
     * not accepted again: not for a login, a disable, a confirmation or a setup.
     *
     * @param TwoFactorUserSetting $setting The setting with the TOTP secret.
     * @param string               $code    The code as typed.
     *
     * @return bool Whether the code is valid and its time step is later than that of the last code accepted.
     */
    private function isUnusedTotpCode(TwoFactorUserSetting $setting, #[SensitiveParameter] string $code): bool
    {
        $encryptedSecret = $setting->getTotpSecret();

        if ($encryptedSecret === null) {
            return false;
        }

        $timeStep = $this->totpService->findTimeStepOfCode($this->totpService->decryptSecret($encryptedSecret), $code);

        if ($timeStep === null) {
            return false;
        }

        return $this->settingRepository->claimTotpTimeStepOnce($setting, $timeStep);
    }
}
