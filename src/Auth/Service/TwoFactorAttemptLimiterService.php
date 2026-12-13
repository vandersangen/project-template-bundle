<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Limits the attempts at a second factor per account (verify_limit: by default 5 in a sliding window of 5 minutes),
 * whichever route they come in through and whether they are a TOTP code, a code by mail or a backup code. Per account,
 * not per challenge: a new login gives a new challenge, but not new attempts.
 */
final readonly class TwoFactorAttemptLimiterService
{
    private const string LIMITER_ID = 'two_factor_verify';

    private RateLimiterFactory $limiterFactory;

    /**
     * @param CacheItemPoolInterface             $cache       Holds the counts; the application cache, so every
     *                                                        server of the project shares them.
     * @param array{limit: int, interval: string} $verifyLimit The configured limit and its interval.
     */
    public function __construct(CacheItemPoolInterface $cache, array $verifyLimit)
    {
        $this->limiterFactory = new RateLimiterFactory(
            [
                'id' => self::LIMITER_ID,
                'policy' => 'sliding_window',
                'limit' => $verifyLimit['limit'],
                'interval' => $verifyLimit['interval'],
            ],
            new CacheStorage($cache),
        );
    }

    /**
     * Counts an attempt of the account, before its code is checked.
     *
     * @param TwoFactorSubject $subject The account that tries a code.
     *
     * @throws TooManyTwoFactorAttemptsException When the account has no attempts left; the code must not be checked.
     */
    public function claimAttemptOf(TwoFactorSubject $subject): void
    {
        $limit = $this->limiterOf($subject)->consume();

        if ($limit->isAccepted()) {
            return;
        }

        $retryAfterSeconds = (int) ceil((float) $limit->getRetryAfter()->format('U.u') - microtime(true));

        throw new TooManyTwoFactorAttemptsException(max(1, $retryAfterSeconds));
    }

    /**
     * Forgets the attempts of the account, after a code proved its second factor.
     *
     * @param TwoFactorSubject $subject The account.
     */
    public function resetAttemptsOf(TwoFactorSubject $subject): void
    {
        $this->limiterOf($subject)->reset();
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return LimiterInterface The limiter of the account, per owner type and id.
     */
    private function limiterOf(TwoFactorSubject $subject): LimiterInterface
    {
        $key = sprintf('%s-%d', $subject->getTwoFactorOwnerType()->value, (int) $subject->getId());

        return $this->limiterFactory->create($key);
    }
}
