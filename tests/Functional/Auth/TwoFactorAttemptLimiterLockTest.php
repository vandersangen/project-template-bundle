<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorAttemptLimiterService;

/**
 * The limiter in the container counts under the lock factory of the project (framework.lock), so parallel attempts
 * cannot together pass the limit.
 */
class TwoFactorAttemptLimiterLockTest extends KernelTestCase
{
    public function testTheLimiterGetsTheLockFactoryOfTheProject(): void
    {
        $service = static::getContainer()->get(TwoFactorAttemptLimiterService::class);
        $limiterFactory = (new ReflectionProperty(TwoFactorAttemptLimiterService::class, 'limiterFactory'))
            ->getValue($service);

        self::assertSame(
            static::getContainer()->get('lock.factory'),
            (new ReflectionProperty(RateLimiterFactory::class, 'lockFactory'))->getValue($limiterFactory),
        );
    }
}
