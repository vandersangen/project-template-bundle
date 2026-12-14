<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorActionException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorActionNotConfirmedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUsedConfirmationRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * Confirms an action of a signed-in account with its second factor, such as deleting the account or changing its
 * address: the project asks for a proof before it does the action.
 *
 * The method start() mails a code for the method by mail (an authenticator app has nothing to send), bound to the
 * action: confirm() accepts it for that action only, and refuses it for another as a wrong code. confirm()
 * checks a code of the method or a backup code, counted by verify_limit, and hands out a proof: an encrypted (so
 * tamper-proof) token with the owner, the action, an expiry five minutes ahead and a nonce. assertConfirmed() accepts
 * that proof once for that account and action: the nonce is stored in two_factor_used_confirmations, whose unique
 * index lets only one of parallel requests through.
 */
final readonly class TwoFactorConfirmationService
{
    private const int PROOF_TTL_SECONDS = 300;
    private const string ACTION_PATTERN = '/^[a-z][a-z0-9_.-]{0,63}$/';

    /**
     * @param TwoFactorSetupService               $setupService               The confirmed setting and the check of a
     *                                                                        code.
     * @param EmailTwoFactorCodeService           $emailCodeService           Mails the code for the method by mail.
     * @param CredentialEncryptor                 $encryptor                  Encrypts and authenticates the proof.
     * @param TwoFactorUsedConfirmationRepository $usedConfirmationRepository The nonces of accepted proofs.
     * @param ClockInterface                      $clock                      The current time.
     */
    public function __construct(
        private TwoFactorSetupService $setupService,
        private EmailTwoFactorCodeService $emailCodeService,
        private CredentialEncryptor $encryptor,
        private TwoFactorUsedConfirmationRepository $usedConfirmationRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Starts confirming an action: mails a code for the method by mail; with an authenticator app the account types
     * its current code.
     *
     * @param TwoFactorSubject $subject The signed-in account.
     * @param string           $action  The name of the action, as the project calls it.
     *
     * @return TwoFactorMethodType The method of the account, so a client knows which code to ask for.
     *
     * @throws InvalidTwoFactorActionException     When the action is not a valid name.
     * @throws TwoFactorNotEnabledException        When the account has no confirmed method.
     * @throws NoTwoFactorEmailAddressException    When the method by mail has no address to send to.
     * @throws TwoFactorCodeResendTooSoonException When the previous code for an action is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mail with the code could not be sent.
     * @throws Throwable                           When storing the code fails.
     */
    public function start(TwoFactorSubject $subject, string $action): TwoFactorMethodType
    {
        $this->refuseInvalidAction($action);

        $setting = $this->setupService->findConfirmedSettingOf($subject) ?? throw new TwoFactorNotEnabledException();
        $method = $setting->getMethod();

        if ($method === TwoFactorMethodType::EMAIL) {
            $this->emailCodeService->sendCode($subject, TwoFactorPurpose::CONFIRM_ACTION, $action);
        }

        return $method;
    }

    /**
     * Checks the code and hands out a proof that the account confirmed the action.
     *
     * @param TwoFactorSubject $subject The signed-in account.
     * @param string           $action  The name of the action.
     * @param string           $code    A TOTP code, the code mailed by start() for this action, or an unused backup
     *                                  code (used up).
     *
     * @return string The proof, valid for five minutes, for this account and this action only.
     *
     * @throws InvalidTwoFactorActionException   When the action is not a valid name.
     * @throws TwoFactorNotEnabledException      When the account has no confirmed method.
     * @throws TooManyTwoFactorAttemptsException When the account has no attempts left; the code is not checked.
     * @throws InvalidTwoFactorCodeException     When the code is wrong.
     */
    public function confirm(TwoFactorSubject $subject, string $action, #[SensitiveParameter] string $code): string
    {
        $this->refuseInvalidAction($action);

        $setting = $this->setupService->findConfirmedSettingOf($subject) ?? throw new TwoFactorNotEnabledException();

        $isConfirmed = $this->setupService->verifySecondFactor(
            $subject,
            $setting,
            $code,
            TwoFactorPurpose::CONFIRM_ACTION,
            mailCodeContext: $action,
        );

        if (!$isConfirmed) {
            throw new InvalidTwoFactorCodeException();
        }

        $payload = json_encode([
            'own' => $subject->getTwoFactorOwnerType()->value,
            'uid' => $subject->getId(),
            'act' => $action,
            'exp' => $this->clock->now()->getTimestamp() + self::PROOF_TTL_SECONDS,
            'non' => bin2hex(random_bytes(16)),
        ], JSON_THROW_ON_ERROR);

        return $this->encryptor->encrypt($payload);
    }

    /**
     * Accepts a proof of confirm() once, for the account and the action it was handed out for. Call it right before
     * the action is done.
     *
     * @param TwoFactorSubject $subject The signed-in account.
     * @param string           $action  The name of the action about to be done.
     * @param string           $token   The proof as the client sent it.
     *
     * @throws TwoFactorActionNotConfirmedException When the proof is invalid, tampered with, expired, of another
     *                                              account or action, or was accepted before.
     */
    public function assertConfirmed(TwoFactorSubject $subject, string $action, string $token): void
    {
        $proof = $this->readProof($token);
        $now = $this->clock->now();

        if ($proof === null || $proof['exp'] < $now->getTimestamp()) {
            throw new TwoFactorActionNotConfirmedException();
        }

        if ($proof['own'] !== $subject->getTwoFactorOwnerType()->value || $proof['uid'] !== $subject->getId()) {
            throw new TwoFactorActionNotConfirmedException();
        }

        if ($proof['act'] !== $action) {
            throw new TwoFactorActionNotConfirmedException();
        }

        $this->usedConfirmationRepository->removeExpiredBefore($now);

        if (!$this->usedConfirmationRepository->claimNonceOnce($proof['non'], $now->setTimestamp($proof['exp']))) {
            throw new TwoFactorActionNotConfirmedException();
        }
    }

    /**
     * @param string $action The name of the action.
     *
     * @throws InvalidTwoFactorActionException When it is not a-z, then up to 63 of a-z, 0-9, dot, dash and underscore.
     */
    private function refuseInvalidAction(string $action): void
    {
        if (preg_match(self::ACTION_PATTERN, $action) !== 1) {
            throw new InvalidTwoFactorActionException();
        }
    }

    /**
     * @param string $token The proof as the client sent it.
     *
     * @return array{own: string, uid: int, act: string, exp: int, non: string}|null The proof, or null when it cannot
     *                                                                                 be decrypted or is incomplete.
     */
    private function readProof(string $token): ?array
    {
        try {
            $proof = json_decode($this->encryptor->decrypt($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($proof)) {
            return null;
        }

        $isComplete = is_string($proof['own'] ?? null)
            && is_int($proof['uid'] ?? null)
            && is_string($proof['act'] ?? null)
            && is_int($proof['exp'] ?? null)
            && is_string($proof['non'] ?? null);

        return $isComplete ? $proof : null;
    }
}
