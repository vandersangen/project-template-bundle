<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Clock\MockClock;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorChallengeService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class TwoFactorChallengeServiceTest extends TestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-12 10:00:00');
    }

    /**
     * @return iterable<string, array{TwoFactorSubject, TwoFactorOwnerType}>
     */
    public static function subjects(): iterable
    {
        yield 'user' => [self::user(42), TwoFactorOwnerType::USER];
        yield 'super admin' => [self::superAdminUser(42), TwoFactorOwnerType::SUPER_ADMIN];
    }

    #[DataProvider('subjects')]
    public function testMintAndResolveRoundTripPerOwnerType(TwoFactorSubject $subject, TwoFactorOwnerType $type): void
    {
        $service = $this->service();

        $claim = $service->resolve($service->mint($subject, TwoFactorPurpose::LOGIN), TwoFactorPurpose::LOGIN);

        $this->assertNotNull($claim);
        $this->assertSame($type, $claim->ownerType);
        $this->assertSame(42, $claim->ownerId);
    }

    public function testChallengeOfTheOtherPurposeResolvesToNull(): void
    {
        $service = $this->service();

        $loginChallenge = $service->mint(self::user(42), TwoFactorPurpose::LOGIN);
        $setupChallenge = $service->mint(self::user(42), TwoFactorPurpose::SETUP);

        $this->assertNull($service->resolve($loginChallenge, TwoFactorPurpose::SETUP));
        $this->assertNull($service->resolve($setupChallenge, TwoFactorPurpose::LOGIN));
    }

    public function testLoginChallengeExpiresAfterFiveMinutes(): void
    {
        $service = $this->service();
        $challenge = $service->mint(self::user(42), TwoFactorPurpose::LOGIN);

        $this->clock->sleep(300);
        $this->assertNotNull($service->resolve($challenge, TwoFactorPurpose::LOGIN));

        $this->clock->sleep(1);
        $this->assertNull($service->resolve($challenge, TwoFactorPurpose::LOGIN));
    }

    public function testSetupChallengeExpiresAfterFifteenMinutes(): void
    {
        $service = $this->service();
        $challenge = $service->mint(self::user(42), TwoFactorPurpose::SETUP);

        $this->clock->sleep(900);
        $this->assertNotNull($service->resolve($challenge, TwoFactorPurpose::SETUP));

        $this->clock->sleep(1);
        $this->assertNull($service->resolve($challenge, TwoFactorPurpose::SETUP));
    }

    public function testChallengeDoesNotLeakTheOwnerId(): void
    {
        $challenge = $this->service()->mint(self::user(4242), TwoFactorPurpose::LOGIN);

        $this->assertStringNotContainsString('4242', $challenge);
    }

    public function testTamperedChallengeIsRejected(): void
    {
        $service = $this->service();
        $challenge = $service->mint(self::user(42), TwoFactorPurpose::LOGIN);

        $this->assertNull($service->resolve($challenge . 'x', TwoFactorPurpose::LOGIN));
    }

    public function testGarbageChallengeIsRejected(): void
    {
        $this->assertNull($this->service()->resolve('not-a-real-token', TwoFactorPurpose::LOGIN));
    }

    public function testChallengeFromADifferentSecretIsRejected(): void
    {
        $minted = new TwoFactorChallengeService(new CredentialEncryptor('secret-a'), $this->clock)
            ->mint(self::user(42), TwoFactorPurpose::LOGIN);
        $other = new TwoFactorChallengeService(new CredentialEncryptor('secret-b'), $this->clock);

        $this->assertNull($other->resolve($minted, TwoFactorPurpose::LOGIN));
    }

    public function testPayloadWithAnUnknownOwnerTypeIsRejected(): void
    {
        $encryptor = new CredentialEncryptor('test-secret');
        $forged = $encryptor->encrypt((string) json_encode([
            'uid' => 42,
            'own' => 'robot',
            'pur' => 'login',
            'exp' => $this->clock->now()->getTimestamp() + 60,
        ]));

        $this->assertNull($this->service()->resolve($forged, TwoFactorPurpose::LOGIN));
    }

    private function service(): TwoFactorChallengeService
    {
        return new TwoFactorChallengeService(new CredentialEncryptor('test-secret'), $this->clock);
    }

    private static function user(int $id): User
    {
        $user = new User();
        new ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }

    private static function superAdminUser(int $id): SuperAdminUser
    {
        $superAdminUser = new SuperAdminUser();
        new ReflectionProperty(SuperAdminUser::class, 'id')->setValue($superAdminUser, $id);

        return $superAdminUser;
    }
}
