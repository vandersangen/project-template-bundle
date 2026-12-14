<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\TwoFactorCodeMailRendererInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * Sends a two-factor code by mail and checks a code that was typed in.
 *
 * A code is stored only as a keyed hash, and the stored copy of the mail shows a mask in its place. Only the newest
 * code of a purpose counts, so a new code makes the previous one useless. A code can be bound to a context, such as
 * the action it confirms: it is then stored with a keyed hash of that context and only valid for it.
 */
final readonly class EmailTwoFactorCodeService
{
    private const string HASH_CONTEXT = 'two_factor_code';
    private const string CONTEXT_HASH_CONTEXT = 'two_factor_code_context';
    private const string MASK = '••••••';
    private const string KEEP_CODES_FOR = '-1 day';
    private const int LIMIT_WINDOW_SECONDS = 3600;

    /**
     * @param TwoFactorCodeRepository            $codeRepository      The stored codes.
     * @param TwoFactorPolicyService             $policyService       The code settings of the project.
     * @param CredentialEncryptor                $credentialEncryptor Makes the keyed hash of a code.
     * @param MailService                        $mailService         Sends the mail at once.
     * @param TwoFactorCodeMailRendererInterface $mailRenderer        Renders the mail.
     * @param ClockInterface                     $clock               The current time.
     * @param EntityManagerInterface             $entityManager       Runs the check of the limits and the storing of a
     *                                                                code in one transaction.
     */
    public function __construct(
        private TwoFactorCodeRepository $codeRepository,
        private TwoFactorPolicyService $policyService,
        private CredentialEncryptor $credentialEncryptor,
        private MailService $mailService,
        private TwoFactorCodeMailRendererInterface $mailRenderer,
        private ClockInterface $clock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Makes a new code for the purpose and mails it to the account; the previous code of that purpose stops counting.
     * Refused while the previous code is younger than resend_after_seconds and can still be used.
     *
     * @param TwoFactorSubject $subject The account the code is for.
     * @param TwoFactorPurpose $purpose What the code is for.
     * @param string|null      $context What the code is bound to, such as the action it confirms; verifyCode() then
     *                                  accepts it only with the same context. Null: bound to its purpose only.
     *
     * @throws NoTwoFactorEmailAddressException    When the account has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the previous code of the purpose is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mailer could not send the mail or the address is not valid;
     *                                             the code then stays stored and counts towards the limits.
     * @throws Throwable                           When the transaction fails; it is then rolled back and the entity
     *                                             manager closed.
     */
    public function sendCode(TwoFactorSubject $subject, TwoFactorPurpose $purpose, ?string $context = null): void
    {
        $this->sendNewCode($subject, $purpose, true, $context);
    }

    /**
     * As sendCode(), without the wait after the previous code: a login always mails a new code, and the previous one
     * stops counting. The hourly limit still applies.
     *
     * @param TwoFactorSubject $subject The account the code is for.
     * @param TwoFactorPurpose $purpose What the code is for.
     *
     * @throws NoTwoFactorEmailAddressException When the account has no mail address.
     * @throws TooManyTwoFactorCodesException   When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException    When the mailer could not send the mail or the address is not valid;
     *                                          the code then stays stored and counts towards the limits.
     * @throws Throwable                        When the transaction fails; it is then rolled back and the entity
     *                                          manager closed.
     */
    public function sendCodeAtOnce(TwoFactorSubject $subject, TwoFactorPurpose $purpose): void
    {
        $this->sendNewCode($subject, $purpose, false, null);
    }

    /**
     * Checks a typed code against the newest code of the purpose. Spaces and dashes in the input are ignored.
     *
     * Every comparison first claims an attempt in the database, so parallel guesses cannot exceed max_attempts; the
     * right code counts as an attempt too, but is then used up, so its count no longer matters. Of parallel requests
     * with the right code, only the one that marks it used succeeds. Input that is not digits claims no attempt.
     *
     * A code bound to a context (sendCode()) is right only with the same context, and a code bound to none only
     * without; a code with another context claims an attempt like a wrong code.
     *
     * @param TwoFactorSubject $subject The account that types the code.
     * @param TwoFactorPurpose $purpose What the code is for.
     * @param string           $code    The code as typed.
     * @param string|null      $context What the code must be bound to, such as the action it confirms, or null.
     *
     * @return bool Whether the code is right and could still be used.
     */
    public function verifyCode(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        #[SensitiveParameter] string $code,
        ?string $context = null,
    ): bool {
        $normalisedCode = $this->normaliseCode($code);

        if (preg_match('/^\d+$/', $normalisedCode) !== 1) {
            return false;
        }

        $settings = $this->policyService->emailCodeSettings();
        $now = $this->clock->now();
        $storedCode = $this->codeRepository->findLatestCodeOf($subject, $purpose);

        if ($storedCode === null) {
            return false;
        }

        if (!$this->codeRepository->claimAttemptOn($storedCode, $settings['max_attempts'], $now)) {
            return false;
        }

        $codeHash = $this->credentialEncryptor->keyedHash($normalisedCode, self::HASH_CONTEXT);

        if (!hash_equals($storedCode->getCodeHash(), $codeHash)) {
            return false;
        }

        if (!$this->isBoundTo($storedCode, $context)) {
            return false;
        }

        return $this->codeRepository->markUsedOnce($storedCode, $now);
    }

    /**
     * Tells a code by mail apart from a backup code without checking either, so a backup code never costs an attempt
     * on the code by mail.
     *
     * @param string $code The code as typed.
     *
     * @return bool Whether the input, spaces and dashes ignored, is exactly as many digits as a code by mail has.
     */
    public function isShapedLikeCode(#[SensitiveParameter] string $code): bool
    {
        $length = $this->policyService->emailCodeSettings()['length'];

        return preg_match(sprintf('/^\d{%d}$/', $length), $this->normaliseCode($code)) === 1;
    }

    /**
     * @param TwoFactorCode $storedCode The stored code.
     * @param string|null   $context    The context the caller asks for, or null.
     *
     * @return bool Whether the code is bound to exactly that context, or to none when null is asked for.
     */
    private function isBoundTo(TwoFactorCode $storedCode, ?string $context): bool
    {
        $storedContextHash = $storedCode->getContextHash();

        if ($context === null || $storedContextHash === null) {
            return $context === null && $storedContextHash === null;
        }

        return hash_equals($storedContextHash, $this->contextHashOf($context));
    }

    /**
     * @param string $context What a code is bound to.
     *
     * @return string The keyed hash of the context, as stored with the code.
     */
    private function contextHashOf(string $context): string
    {
        return $this->credentialEncryptor->keyedHash($context, self::CONTEXT_HASH_CONTEXT);
    }

    /**
     * @param string $code The code as typed.
     *
     * @return string The code without spaces and dashes.
     */
    private function normaliseCode(#[SensitiveParameter] string $code): string
    {
        return preg_replace('/[\s\-]+/u', '', $code) ?? '';
    }

    /**
     * The wait counts only while the previous code can still be used: after it was used, expired or ran out of
     * attempts, a new one may be sent at once (the hourly limit still counts it).
     *
     * @param TwoFactorSubject  $subject            The account.
     * @param TwoFactorPurpose  $purpose            What the code is for.
     * @param int               $resendAfterSeconds How long after a usable code a new one may be sent.
     * @param int               $maxAttempts        How many attempts a code allows.
     * @param DateTimeImmutable $now                The current time.
     *
     * @throws TwoFactorCodeResendTooSoonException When the previous usable code of the purpose is younger than allowed.
     */
    private function refuseWhenResentTooSoon(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        int $resendAfterSeconds,
        int $maxAttempts,
        DateTimeImmutable $now,
    ): void {
        $previousCode = $this->codeRepository->findLatestCodeOf($subject, $purpose);

        if ($previousCode === null) {
            return;
        }

        if (!$this->codeRepository->isUsable($previousCode, $maxAttempts, $now)) {
            return;
        }

        $secondsToWait = $previousCode->getCreatedAt()->getTimestamp() + $resendAfterSeconds - $now->getTimestamp();

        if ($secondsToWait > 0) {
            throw new TwoFactorCodeResendTooSoonException($secondsToWait);
        }
    }

    /**
     * @param TwoFactorSubject  $subject    The account.
     * @param int               $maxPerHour How many codes an account may get in an hour.
     * @param DateTimeImmutable $now        The current time.
     *
     * @throws TooManyTwoFactorCodesException When the account got the maximum number of codes this hour.
     */
    private function refuseWhenHourlyLimitReached(
        TwoFactorSubject $subject,
        int $maxPerHour,
        DateTimeImmutable $now,
    ): void {
        $windowStart = $now->modify(sprintf('-%d seconds', self::LIMIT_WINDOW_SECONDS));
        $codesThisHour = $this->codeRepository->countCodesOfSince($subject, $windowStart);

        if ($codesThisHour < $maxPerHour) {
            return;
        }

        $oldestCode = $this->codeRepository->findOldestCodeOfSince($subject, $windowStart);
        $oldestCreatedAt = $oldestCode?->getCreatedAt()->getTimestamp() ?? $now->getTimestamp();
        $secondsToWait = $oldestCreatedAt + self::LIMIT_WINDOW_SECONDS - $now->getTimestamp();

        throw new TooManyTwoFactorCodesException(max(1, $secondsToWait));
    }

    /**
     * The limits are read and the code is stored in one transaction under a lock on the account, so parallel requests
     * cannot both pass the limits. The mail goes out after the commit, outside the lock.
     *
     * @param TwoFactorSubject $subject                  The account the code is for.
     * @param TwoFactorPurpose $purpose                  What the code is for.
     * @param bool             $waitAfterAUsablePrevious Whether resend_after_seconds applies.
     * @param string|null      $context                  What the code is bound to, or null.
     *
     * @throws NoTwoFactorEmailAddressException    When the account has no mail address.
     * @throws TwoFactorCodeResendTooSoonException When the wait applies and the previous code is younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     * @throws TwoFactorCodeNotSentException       When the mailer could not send the mail or the address is not valid.
     * @throws Throwable                           When the transaction fails; it is then rolled back and the entity
     *                                             manager closed.
     */
    private function sendNewCode(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        bool $waitAfterAUsablePrevious,
        ?string $context,
    ): void {
        $email = $subject->getTwoFactorEmail();

        if ($email === null || $email === '') {
            throw new NoTwoFactorEmailAddressException();
        }

        $settings = $this->policyService->emailCodeSettings();
        $this->entityManager->beginTransaction();

        try {
            $code = $this->storeNewCodeWithinLimits($subject, $purpose, $settings, $waitAfterAUsablePrevious, $context);
            $this->entityManager->commit();
        } catch (TwoFactorCodeResendTooSoonException | TooManyTwoFactorCodesException $refusal) {
            // A limit refuses before anything is stored, so nothing in memory needs undoing: the entity manager stays
            // open for the caller, such as a login that goes on without a code.
            $this->rollBackWhenActive();

            throw $refusal;
        } catch (Throwable $exception) {
            $this->rollBackWhenActive();
            $this->entityManager->close();

            throw $exception;
        }

        $this->mailCode($email, $subject, $purpose, $code, $settings['valid_minutes']);
    }

    /**
     * Locks the account, checks the limits and stores a new code; runs inside the transaction of sendNewCode().
     *
     * @param TwoFactorSubject   $subject                  The account the code is for.
     * @param TwoFactorPurpose   $purpose                  What the code is for.
     * @param array<string, int> $settings                 The code settings of
     *                                                     TwoFactorPolicyService::emailCodeSettings().
     * @param bool               $waitAfterAUsablePrevious Whether resend_after_seconds applies.
     * @param string|null        $context                  What the code is bound to, or null.
     *
     * @return string The new code, to be mailed.
     *
     * @throws TwoFactorCodeResendTooSoonException When the wait applies and the previous usable code of the purpose is
     *                                             younger than allowed.
     * @throws TooManyTwoFactorCodesException      When the account got the maximum number of codes this hour.
     */
    private function storeNewCodeWithinLimits(
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        array $settings,
        bool $waitAfterAUsablePrevious,
        ?string $context,
    ): string {
        $this->codeRepository->lockOwnerOf($subject);
        $now = $this->clock->now();

        if ($waitAfterAUsablePrevious) {
            $this->refuseWhenResentTooSoon(
                $subject,
                $purpose,
                $settings['resend_after_seconds'],
                $settings['max_attempts'],
                $now,
            );
        }

        $this->refuseWhenHourlyLimitReached($subject, $settings['max_per_hour'], $now);

        $this->codeRepository->removeCodesOfOlderThan($subject, $now->modify(self::KEEP_CODES_FOR));

        $code = $this->generateCode($settings['length']);
        $expiresAt = $now->modify(sprintf('+%d minutes', $settings['valid_minutes']));
        $codeHash = $this->credentialEncryptor->keyedHash($code, self::HASH_CONTEXT);
        $contextHash = $context === null ? null : $this->contextHashOf($context);
        $this->codeRepository->save(new TwoFactorCode($subject, $purpose, $codeHash, $now, $expiresAt, $contextHash));

        return $code;
    }

    /**
     * Rolls back the transaction of sendNewCode() when it is still open. After a failure other than a refusal of a
     * limit, sendNewCode() closes the entity manager too: the code it persisted is not rolled back in memory.
     */
    private function rollBackWhenActive(): void
    {
        if ($this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->rollback();
        }
    }

    /**
     * @param int $length The number of digits.
     *
     * @return string A random code of exactly that many digits, leading zeros included.
     */
    private function generateCode(int $length): string
    {
        return str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    }

    /**
     * @param string           $email        The address the code goes to.
     * @param TwoFactorSubject $subject      The account the code is for.
     * @param TwoFactorPurpose $purpose      What the code is for.
     * @param string           $code         The code.
     * @param int              $validMinutes How many minutes the code is valid.
     *
     * @throws TwoFactorCodeNotSentException When the mailer could not send the mail, or the address is not valid.
     */
    private function mailCode(
        string $email,
        TwoFactorSubject $subject,
        TwoFactorPurpose $purpose,
        #[SensitiveParameter] string $code,
        int $validMinutes,
    ): void {
        $mail = $this->mailRenderer->render($subject, $purpose, $code, $validMinutes);
        $storedMail = $this->mailRenderer->render($subject, $purpose, self::MASK, $validMinutes);

        try {
            $this->mailService->sendNow($mail->subject, $mail->html, [$email], $storedMail->html);
        } catch (TransportExceptionInterface | RfcComplianceException $exception) {
            throw new TwoFactorCodeNotSentException($exception);
        }
    }
}
