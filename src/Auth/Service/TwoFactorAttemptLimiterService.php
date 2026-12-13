<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Limits the attempts at a second factor, whether they are a TOTP code, a code by mail or a backup code. Not per
 * challenge: a new login gives a new challenge, but not new attempts.
 *
 * A login (not signed in yet) takes an attempt from two limiters, and is refused when either has none left:
 * - verify_limit (by default 5 in 5 minutes) per account and client IP, an IPv6 address by its /64 prefix: someone who
 *   knows the password and guesses codes from one address uses up the attempts of that address only, so the owner
 *   still signs in from another;
 * - verify_limit_per_account (by default 30 in an hour) per account, so many addresses together cannot guess on
 *   without end. An address that is refused already takes nothing from the account.
 * A signed-in account (switching two-factor off, confirming an action) counts under verify_limit per account, with no
 * address and apart from the logins.
 *
 * A count is read and written under a lock of the limiter, so parallel attempts cannot together pass the limit. The
 * lock comes from the project's lock.factory (framework.lock); a project with more than one server (pods) configures a
 * shared lock store there, such as Redis or the database, or the lock holds per server only.
 */
final readonly class TwoFactorAttemptLimiterService
{
    private const string LIMITER_ID = 'two_factor_verify';
    private const string LOGIN_PER_ACCOUNT_LIMITER_ID = 'two_factor_verify_per_account';

    private RateLimiterFactory $limiterFactory;
    private RateLimiterFactory $loginPerAccountLimiterFactory;

    /**
     * @param CacheItemPoolInterface              $cache                 Holds the counts; the application cache, so
     *                                                                   every server of the project shares them.
     * @param LockFactory|null                    $lockFactory           The lock factory of the project; without one
     *                                                                   a lock on a local file, which holds on this
     *                                                                   server only.
     * @param array{limit: int, interval: string} $verifyLimit           The limit per account and address at a login,
     *                                                                   and per account when signed in.
     * @param array{limit: int, interval: string} $verifyLimitPerAccount The limit per account of all logins together.
     */
    public function __construct(
        CacheItemPoolInterface $cache,
        ?LockFactory $lockFactory,
        array $verifyLimit,
        array $verifyLimitPerAccount,
    ) {
        $storage = new CacheStorage($cache);
        $lockFactory ??= new LockFactory(new FlockStore());

        $this->limiterFactory = new RateLimiterFactory(
            [
                'id' => self::LIMITER_ID,
                'policy' => 'sliding_window',
                'limit' => $verifyLimit['limit'],
                'interval' => $verifyLimit['interval'],
            ],
            $storage,
            $lockFactory,
        );
        $this->loginPerAccountLimiterFactory = new RateLimiterFactory(
            [
                'id' => self::LOGIN_PER_ACCOUNT_LIMITER_ID,
                'policy' => 'sliding_window',
                'limit' => $verifyLimitPerAccount['limit'],
                'interval' => $verifyLimitPerAccount['interval'],
            ],
            $storage,
            $lockFactory,
        );
    }

    /**
     * Counts an attempt, before its code is checked.
     *
     * @param TwoFactorSubject $subject  The account that tries a code.
     * @param string|null      $clientIp At a login, the IP of the client: the attempts count per account and address,
     *                                   and per account of all addresses together; null for a signed-in account,
     *                                   whose attempts count per account.
     *
     * @throws TooManyTwoFactorAttemptsException When there are no attempts left; the code must not be checked.
     */
    public function claimAttemptOf(TwoFactorSubject $subject, ?string $clientIp = null): void
    {
        $accountKey = $this->accountKeyOf($subject);

        if ($clientIp === null || $clientIp === '') {
            $this->consumeOrRefuse($this->limiterFactory->create($accountKey));

            return;
        }

        $this->consumeOrRefuse($this->limiterFactory->create($this->addressKeyOf($accountKey, $clientIp)));
        $this->consumeOrRefuse($this->loginPerAccountLimiterFactory->create($accountKey));
    }

    /**
     * Forgets the attempts that claimAttemptOf() counted with the same account and address, after a code proved the
     * second factor: at a login those of the address and those of the account.
     *
     * @param TwoFactorSubject $subject  The account.
     * @param string|null      $clientIp The IP of the client at a login, or null for a signed-in account.
     */
    public function resetAttemptsOf(TwoFactorSubject $subject, ?string $clientIp = null): void
    {
        $accountKey = $this->accountKeyOf($subject);

        if ($clientIp === null || $clientIp === '') {
            $this->limiterFactory->create($accountKey)->reset();

            return;
        }

        $this->limiterFactory->create($this->addressKeyOf($accountKey, $clientIp))->reset();
        $this->loginPerAccountLimiterFactory->create($accountKey)->reset();
    }

    /**
     * @param LimiterInterface $limiter The limiter to take an attempt from.
     *
     * @throws TooManyTwoFactorAttemptsException When it has no attempts left.
     */
    private function consumeOrRefuse(LimiterInterface $limiter): void
    {
        $limit = $limiter->consume();

        if ($limit->isAccepted()) {
            return;
        }

        $retryAfterSeconds = (int) ceil((float) $limit->getRetryAfter()->format('U.u') - microtime(true));

        throw new TooManyTwoFactorAttemptsException(max(1, $retryAfterSeconds));
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return string The key of the account: its owner type and id.
     */
    private function accountKeyOf(TwoFactorSubject $subject): string
    {
        return sprintf('%s-%d', $subject->getTwoFactorOwnerType()->value, (int) $subject->getId());
    }

    /**
     * @param string $accountKey The key of the account.
     * @param string $clientIp   The IP of the client.
     *
     * @return string The key of the account and address; an IPv6 address by its /64 prefix, which one connection
     *                usually has whole, so walking through it gives no new attempts.
     */
    private function addressKeyOf(string $accountKey, string $clientIp): string
    {
        $address = filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? IpUtils::anonymize($clientIp, 0, 8)
            : $clientIp;

        return sprintf('%s-%s', $accountKey, $address);
    }
}
