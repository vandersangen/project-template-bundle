<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Limits the attempts at a second factor (verify_limit: by default 5 in a sliding window of 5 minutes), whether they
 * are a TOTP code, a code by mail or a backup code. Not per challenge: a new login gives a new challenge, but not new
 * attempts.
 *
 * A login (not signed in yet) counts per account and client IP: someone who knows the password and guesses codes from
 * one address uses up the attempts of that address only, so the owner still signs in from another. A signed-in
 * account (switching two-factor off, confirming an action) counts per account, with no address.
 *
 * A count is read and written under a lock of the limiter, so parallel attempts cannot together pass the limit. The
 * lock comes from the project's lock.factory (framework.lock); a project with more than one server (pods) configures a
 * shared lock store there, such as Redis or the database, or the lock holds per server only.
 */
final readonly class TwoFactorAttemptLimiterService
{
    private const string LIMITER_ID = 'two_factor_verify';

    private RateLimiterFactory $limiterFactory;

    /**
     * @param CacheItemPoolInterface              $cache       Holds the counts; the application cache, so every
     *                                                         server of the project shares them.
     * @param LockFactory|null                    $lockFactory The lock factory of the project; without one a lock on
     *                                                         a local file, which holds on this server only.
     * @param array{limit: int, interval: string} $verifyLimit The configured limit and its interval.
     */
    public function __construct(CacheItemPoolInterface $cache, ?LockFactory $lockFactory, array $verifyLimit)
    {
        $this->limiterFactory = new RateLimiterFactory(
            [
                'id' => self::LIMITER_ID,
                'policy' => 'sliding_window',
                'limit' => $verifyLimit['limit'],
                'interval' => $verifyLimit['interval'],
            ],
            new CacheStorage($cache),
            $lockFactory ?? new LockFactory(new FlockStore()),
        );
    }

    /**
     * Counts an attempt of the account, before its code is checked.
     *
     * @param TwoFactorSubject $subject  The account that tries a code.
     * @param string|null      $clientIp At a login, the IP of the client, so the attempts count per account and
     *                                   address; null for a signed-in account, whose attempts count per account.
     *
     * @throws TooManyTwoFactorAttemptsException When there are no attempts left; the code must not be checked.
     */
    public function claimAttemptOf(TwoFactorSubject $subject, ?string $clientIp = null): void
    {
        $limit = $this->limiterOf($subject, $clientIp)->consume();

        if ($limit->isAccepted()) {
            return;
        }

        $retryAfterSeconds = (int) ceil((float) $limit->getRetryAfter()->format('U.u') - microtime(true));

        throw new TooManyTwoFactorAttemptsException(max(1, $retryAfterSeconds));
    }

    /**
     * Forgets the attempts that claimAttemptOf() counted under the same account and address, after a code proved the
     * second factor.
     *
     * @param TwoFactorSubject $subject  The account.
     * @param string|null      $clientIp The IP of the client at a login, or null for a signed-in account.
     */
    public function resetAttemptsOf(TwoFactorSubject $subject, ?string $clientIp = null): void
    {
        $this->limiterOf($subject, $clientIp)->reset();
    }

    /**
     * @param TwoFactorSubject $subject  The account.
     * @param string|null      $clientIp The IP of the client at a login, or null for a signed-in account.
     *
     * @return LimiterInterface The limiter per owner type and id, and per address when one is given.
     */
    private function limiterOf(TwoFactorSubject $subject, ?string $clientIp): LimiterInterface
    {
        $key = sprintf('%s-%d', $subject->getTwoFactorOwnerType()->value, (int) $subject->getId());

        if ($clientIp !== null && $clientIp !== '') {
            $key = sprintf('%s-%s', $key, $clientIp);
        }

        return $this->limiterFactory->create($key);
    }
}
