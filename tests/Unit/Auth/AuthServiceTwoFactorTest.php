<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use OTPHP\TOTP;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Clock\NativeClock;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethod;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\AuthService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TotpService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorChallengeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSubjectService;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\AuthMailSenderInterface;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

class AuthServiceTwoFactorTest extends TestCase
{
    private const string PASSWORD = 'Secret123!';
    private const int USER_ID = 7;

    private TotpService $totpService;
    private TwoFactorChallengeService $challengeService;
    private string $plainSecret;
    private ?TwoFactorMethod $method = null;

    protected function setUp(): void
    {
        $encryptor = new CredentialEncryptor('test-secret');
        $this->totpService = new TotpService($encryptor);
        $this->challengeService = new TwoFactorChallengeService($encryptor, new NativeClock());
        $this->plainSecret = $this->totpService->generateSecret();
    }

    public function testLoginWithoutTwoFactorReturnsToken(): void
    {
        $user = $this->makeUser(twoFactor: false);
        $auth = $this->authService($this->userService($user), $this->jwtManager('jwt-abc'));

        $result = $auth->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertSame('jwt-abc', $result['token']);
        $this->assertArrayNotHasKey('twoFactorRequired', $result);
    }

    public function testLoginWithTwoFactorReturnsChallengeAndNoToken(): void
    {
        $user = $this->makeUser(twoFactor: true);
        $auth = $this->authService($this->userService($user), $this->jwtManagerNeverCalled());

        $result = $auth->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertTrue($result['twoFactorRequired']);
        $this->assertArrayHasKey('challenge', $result);
        $this->assertArrayNotHasKey('token', $result);
        // The challenge must resolve back to this user, for a login only.
        $claim = $this->challengeService->resolve($result['challenge'], TwoFactorPurpose::LOGIN);
        $this->assertSame(TwoFactorOwnerType::USER, $claim?->ownerType);
        $this->assertSame(self::USER_ID, $claim->ownerId);
    }

    public function testLoginWithWrongPasswordReturnsNull(): void
    {
        $user = $this->makeUser(twoFactor: true);
        $auth = $this->authService($this->userService($user), $this->jwtManagerNeverCalled());

        $this->assertNull($auth->login('user@qonnecthub.nl', 'wrong-password'));
    }

    public function testVerifyWithValidTotpCodeReturnsToken(): void
    {
        $user = $this->makeUser(twoFactor: true);
        $methodRepository = $this->methodRepository();
        $methodRepository->expects($this->never())->method('save');
        $auth = $this->authService($this->userService($user), $this->jwtManager('jwt-ok'), $methodRepository);

        $challenge = $this->challengeService->mint($user, TwoFactorPurpose::LOGIN);
        $code = TOTP::createFromSecret($this->plainSecret)->now();

        $result = $auth->verifyTwoFactor($challenge, $code);

        $this->assertSame('jwt-ok', $result['token']);
    }

    public function testVerifyWithInvalidChallengeReturnsNull(): void
    {
        $auth = $this->authService(
            $this->createMock(UserService::class),
            $this->jwtManagerNeverCalled(),
        );

        $code = TOTP::createFromSecret($this->plainSecret)->now();

        $this->assertNull($auth->verifyTwoFactor('garbage-challenge', $code));
    }

    public function testVerifyWithWrongCodeReturnsNull(): void
    {
        $user = $this->makeUser(twoFactor: true);
        $auth = $this->authService($this->userService($user), $this->jwtManagerNeverCalled());

        $challenge = $this->challengeService->mint($user, TwoFactorPurpose::LOGIN);

        $this->assertNull($auth->verifyTwoFactor($challenge, '000000'));
    }

    public function testVerifyWithBackupCodeConsumesItAndReturnsToken(): void
    {
        $codes = $this->totpService->generateBackupCodes();
        $user = $this->makeUser(twoFactor: true, backupHashes: $codes['hashed']);

        $methodRepository = $this->methodRepository();
        $methodRepository->expects($this->once())
            ->method('save')
            ->with($this->callback(
                static fn (TwoFactorMethod $saved): bool => count($saved->getBackupCodes() ?? []) === 7,
            ));

        $auth = $this->authService($this->userService($user), $this->jwtManager('jwt-backup'), $methodRepository);
        $challenge = $this->challengeService->mint($user, TwoFactorPurpose::LOGIN);

        $result = $auth->verifyTwoFactor($challenge, $codes['plain'][0]);

        $this->assertSame('jwt-backup', $result['token']);
    }

    public function testVerifyRejectsUserWithTwoFactorDisabled(): void
    {
        $user = $this->makeUser(twoFactor: false);
        $auth = $this->authService($this->userService($user), $this->jwtManagerNeverCalled());

        $challenge = $this->challengeService->mint($user, TwoFactorPurpose::LOGIN);
        $code = TOTP::createFromSecret($this->plainSecret)->now();

        $this->assertNull($auth->verifyTwoFactor($challenge, $code));
    }

    /**
     * @param bool                $twoFactor
     * @param array<int, string>  $backupHashes
     */
    private function makeUser(bool $twoFactor, array $backupHashes = []): User
    {
        $user = new User();
        $user->setEmail('user@qonnecthub.nl');
        $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setFirstName('Two');
        $user->setLastName('Factor');

        $idProperty = new ReflectionProperty(User::class, 'id');
        $idProperty->setValue($user, self::USER_ID);

        if ($twoFactor) {
            $this->method = new TwoFactorMethod($user, TwoFactorMethodType::TOTP);
            $this->method->setTotpSecret($this->totpService->encryptSecret($this->plainSecret));
            $this->method->confirm(array_values($backupHashes));
        }

        return $user;
    }

    private function userService(User $user): UserService
    {
        $userService = $this->createMock(UserService::class);
        $userService->method('findByEmail')->willReturn($user);
        $userService->method('findById')->with(self::USER_ID)->willReturn($user);

        return $userService;
    }

    private function jwtManager(string $token): JWTTokenManagerInterface
    {
        $jwtManager = $this->createMock(JWTTokenManagerInterface::class);
        $jwtManager->method('create')->willReturn($token);

        return $jwtManager;
    }

    private function jwtManagerNeverCalled(): JWTTokenManagerInterface
    {
        $jwtManager = $this->createMock(JWTTokenManagerInterface::class);
        $jwtManager->expects($this->never())->method('create');

        return $jwtManager;
    }

    /**
     * @return TwoFactorMethodRepository&MockObject
     */
    private function methodRepository(): TwoFactorMethodRepository
    {
        $methodRepository = $this->createMock(TwoFactorMethodRepository::class);
        $methodRepository->method('findMethodOf')->willReturnCallback(fn (): ?TwoFactorMethod => $this->method);

        return $methodRepository;
    }

    private function authService(
        UserService $userService,
        JWTTokenManagerInterface $jwtManager,
        ?TwoFactorMethodRepository $methodRepository = null,
    ): AuthService {
        return new AuthService(
            $userService,
            $jwtManager,
            $this->createMock(AuthMailSenderInterface::class),
            $this->totpService,
            $this->challengeService,
            $methodRepository ?? $this->methodRepository(),
            new TwoFactorSubjectService($userService, $this->createMock(SuperAdminUserRepository::class)),
        );
    }
}
