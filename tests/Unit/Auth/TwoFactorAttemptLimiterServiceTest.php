<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorAttemptLimiterService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

class TwoFactorAttemptLimiterServiceTest extends TestCase
{
    private function subject(TwoFactorOwnerType $ownerType, int $id): TwoFactorSubject
    {
        return new readonly class ($ownerType, $id) implements TwoFactorSubject {
            public function __construct(private TwoFactorOwnerType $ownerType, private int $id)
            {
            }

            public function getId(): ?int
            {
                return $this->id;
            }

            public function getTwoFactorOwnerType(): TwoFactorOwnerType
            {
                return $this->ownerType;
            }

            public function getTwoFactorEmail(): ?string
            {
                return 'a@example.com';
            }

            public function getTwoFactorAccountName(): string
            {
                return 'a@example.com';
            }
        };
    }

    private function service(int $limit = 3): TwoFactorAttemptLimiterService
    {
        return new TwoFactorAttemptLimiterService(
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            ['limit' => $limit, 'interval' => '5 minutes'],
        );
    }

    public function testEveryAttemptIsCountedUnderALockOfTheLimiter(): void
    {
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects($this->once())
            ->method('createLock')
            ->willReturnCallback(self::inMemoryLock(...));
        $service = new TwoFactorAttemptLimiterService(
            new ArrayAdapter(),
            $lockFactory,
            ['limit' => 3, 'interval' => '5 minutes'],
        );

        $service->claimAttemptOf($this->subject(TwoFactorOwnerType::USER, 1));
    }

    public function testWithoutALockFactoryOfTheProjectAnAttemptIsStillCountedUnderALock(): void
    {
        $service = new TwoFactorAttemptLimiterService(
            new ArrayAdapter(),
            null,
            ['limit' => 3, 'interval' => '5 minutes'],
        );
        $limiterFactory = (new ReflectionProperty(TwoFactorAttemptLimiterService::class, 'limiterFactory'))
            ->getValue($service);

        self::assertInstanceOf(
            LockFactory::class,
            (new ReflectionProperty(RateLimiterFactory::class, 'lockFactory'))->getValue($limiterFactory),
        );
    }

    private static function inMemoryLock(string $resource): SharedLockInterface
    {
        return (new LockFactory(new InMemoryStore()))->createLock($resource);
    }

    public function testAttemptsUpToTheLimitPassAndTheNextIsRefusedWithAWait(): void
    {
        $service = $this->service();
        $subject = $this->subject(TwoFactorOwnerType::USER, 1);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $service->claimAttemptOf($subject);
        }

        try {
            $service->claimAttemptOf($subject);
            $this->fail('Expected a TooManyTwoFactorAttemptsException.');
        } catch (TooManyTwoFactorAttemptsException $exception) {
            $this->assertGreaterThan(0, $exception->retryAfterSeconds);
            // The window of 5 minutes, rounded up to a whole second.
            $this->assertLessThanOrEqual(301, $exception->retryAfterSeconds);
        }
    }

    public function testEachAccountHasItsOwnCount(): void
    {
        $service = $this->service(1);
        $service->claimAttemptOf($this->subject(TwoFactorOwnerType::USER, 7));

        $service->claimAttemptOf($this->subject(TwoFactorOwnerType::USER, 8));
        $service->claimAttemptOf($this->subject(TwoFactorOwnerType::SUPER_ADMIN, 7));

        $this->expectException(TooManyTwoFactorAttemptsException::class);

        $service->claimAttemptOf($this->subject(TwoFactorOwnerType::USER, 7));
    }

    public function testALoginCountsPerAccountAndAddressSoAnotherAddressKeepsItsAttempts(): void
    {
        $service = $this->service(1);
        $subject = $this->subject(TwoFactorOwnerType::USER, 3);
        $service->claimAttemptOf($subject, '203.0.113.9');

        $service->claimAttemptOf($subject, '198.51.100.4');
        $service->claimAttemptOf($subject);

        $this->expectException(TooManyTwoFactorAttemptsException::class);

        $service->claimAttemptOf($subject, '203.0.113.9');
    }

    public function testAResetOfALoginForgetsOnlyTheAttemptsFromThatAddress(): void
    {
        $service = $this->service(1);
        $subject = $this->subject(TwoFactorOwnerType::USER, 4);
        $service->claimAttemptOf($subject, '203.0.113.9');
        $service->claimAttemptOf($subject, '198.51.100.4');

        $service->resetAttemptsOf($subject, '198.51.100.4');

        $service->claimAttemptOf($subject, '198.51.100.4');

        $this->expectException(TooManyTwoFactorAttemptsException::class);

        $service->claimAttemptOf($subject, '203.0.113.9');
    }

    public function testAResetStartsTheCountAgain(): void
    {
        $service = $this->service(1);
        $subject = $this->subject(TwoFactorOwnerType::USER, 1);
        $service->claimAttemptOf($subject);

        $service->resetAttemptsOf($subject);

        $service->claimAttemptOf($subject);

        $this->expectException(TooManyTwoFactorAttemptsException::class);

        $service->claimAttemptOf($subject);
    }
}
