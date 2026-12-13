<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorMethodAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\AuthMailSenderInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Result\TwoFactorLoginStep;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\AuthService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorLoginService;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * How AuthService turns the steps of TwoFactorLoginService into the JSON payloads of the bundle's login routes.
 */
class AuthServiceTwoFactorTest extends TestCase
{
    private const string PASSWORD = 'Secret123!';

    private User $user;

    /**
     * @var TwoFactorLoginService&MockObject
     */
    private TwoFactorLoginService $loginService;

    protected function setUp(): void
    {
        $this->user = new User();
        $this->user->setEmail('user@qonnecthub.nl');
        $this->user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $this->user->setFirstName('Two');
        $this->user->setLastName('Factor');

        $this->loginService = $this->createMock(TwoFactorLoginService::class);
    }

    public function testCompleteStepGivesAToken(): void
    {
        $this->loginService->method('startAfterPassword')->willReturn(TwoFactorLoginStep::complete());

        $result = $this->authService($this->jwtManager('jwt-abc'))->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertSame('jwt-abc', $result['token'] ?? null);
        $this->assertArrayNotHasKey('twoFactorRequired', $result ?? []);
    }

    public function testCodeRequiredStepGivesTheMethodAndChallengeAndNoToken(): void
    {
        $this->loginService->method('startAfterPassword')
            ->willReturn(TwoFactorLoginStep::codeRequired(TwoFactorMethodType::EMAIL, 'login-challenge', false));

        $result = $this->authService($this->jwtManagerNeverCalled())->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertSame(
            ['twoFactorRequired' => true, 'method' => 'email', 'challenge' => 'login-challenge', 'codeSent' => false],
            $result,
        );
    }

    public function testCodeRequiredStepOfAnAppSaysNothingAboutAMail(): void
    {
        $this->loginService->method('startAfterPassword')
            ->willReturn(TwoFactorLoginStep::codeRequired(TwoFactorMethodType::TOTP, 'login-challenge'));

        $result = $this->authService($this->jwtManagerNeverCalled())->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertSame(
            ['twoFactorRequired' => true, 'method' => 'totp', 'challenge' => 'login-challenge'],
            $result,
        );
    }

    public function testRegisterOfARequiredUserTypeGivesTheSetupStepAndNoToken(): void
    {
        $this->loginService->method('startAfterPassword')->willReturn(TwoFactorLoginStep::setupRequired(
            'setup-challenge',
            [TwoFactorMethodType::TOTP],
        ));
        $userService = $this->createMock(UserService::class);
        $userService->method('findByEmail')->willReturn(null);
        $userService->method('createUser')->willReturn($this->user);
        $authService = new AuthService(
            $userService,
            $this->jwtManagerNeverCalled(),
            $this->createMock(AuthMailSenderInterface::class),
            $this->loginService,
            $this->createStub(EntityManagerInterface::class),
        );

        $result = $authService->register('user@qonnecthub.nl', self::PASSWORD, 'Two', 'Factor');

        $this->assertSame(
            ['twoFactorSetupRequired' => true, 'challenge' => 'setup-challenge', 'methods' => ['totp']],
            $result,
        );
    }

    public function testARegisterThatFailsRollsBackAndClosesTheEntityManager(): void
    {
        $this->loginService->method('startAfterPassword')
            ->willThrowException(new NoTwoFactorMethodAvailableException());
        $userService = $this->createMock(UserService::class);
        $userService->method('findByEmail')->willReturn(null);
        $userService->method('createUser')->willReturn($this->user);
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects($this->never())->method('commit');
        $entityManager->expects($this->once())->method('rollback');
        $entityManager->expects($this->once())->method('close');
        $authService = new AuthService(
            $userService,
            $this->jwtManagerNeverCalled(),
            $this->createMock(AuthMailSenderInterface::class),
            $this->loginService,
            $entityManager,
        );

        $this->expectException(NoTwoFactorMethodAvailableException::class);

        $authService->register('user@qonnecthub.nl', self::PASSWORD, 'Two', 'Factor');
    }

    public function testSetupRequiredStepGivesTheChallengeAndTheMethodsAndNoToken(): void
    {
        $this->loginService->method('startAfterPassword')->willReturn(TwoFactorLoginStep::setupRequired(
            'setup-challenge',
            [TwoFactorMethodType::TOTP, TwoFactorMethodType::EMAIL],
        ));

        $result = $this->authService($this->jwtManagerNeverCalled())->login('user@qonnecthub.nl', self::PASSWORD);

        $this->assertSame(
            ['twoFactorSetupRequired' => true, 'challenge' => 'setup-challenge', 'methods' => ['totp', 'email']],
            $result,
        );
    }

    public function testWrongPasswordReturnsNullWithoutAStep(): void
    {
        $this->loginService->expects($this->never())->method('startAfterPassword');

        $this->assertNull($this->authService($this->jwtManagerNeverCalled())->login('user@qonnecthub.nl', 'wrong'));
    }

    public function testVerifiedCodeGivesAToken(): void
    {
        $this->loginService->method('completeWithCode')
            ->with('login-challenge', '123456', TwoFactorOwnerType::USER, '203.0.113.9')
            ->willReturn($this->user);

        $result = $this->authService($this->jwtManager('jwt-ok'))
            ->verifyTwoFactor('login-challenge', '123456', '203.0.113.9');

        $this->assertSame('jwt-ok', $result['token'] ?? null);
    }

    public function testRefusedCodeReturnsNull(): void
    {
        $this->loginService->method('completeWithCode')->willReturn(null);

        $this->assertNull($this->authService($this->jwtManagerNeverCalled())->verifyTwoFactor('challenge', '000000'));
    }

    public function testSuperAdminChallengeGivesNoUserToken(): void
    {
        $this->loginService->method('completeWithCode')->willReturn(new SuperAdminUser());

        $this->assertNull($this->authService($this->jwtManagerNeverCalled())->verifyTwoFactor('challenge', '123456'));
    }

    public function testConfirmedSetupGivesATokenAndTheBackupCodes(): void
    {
        $this->loginService->method('confirmSetupWithChallenge')
            ->with('setup-challenge', '123456', TwoFactorOwnerType::USER)
            ->willReturn(['subject' => $this->user, 'backupCodes' => ['aaaaa-bbbbb']]);

        $authService = $this->authService($this->jwtManager('jwt-setup'));

        $result = $authService->confirmTwoFactorSetup('setup-challenge', '123456');

        $this->assertSame('jwt-setup', $result['token'] ?? null);
        $this->assertSame(['aaaaa-bbbbb'], $result['backupCodes'] ?? null);
    }

    private function authService(JWTTokenManagerInterface $jwtManager): AuthService
    {
        $userService = $this->createMock(UserService::class);
        $userService->method('findByEmail')->willReturn($this->user);

        return new AuthService(
            $userService,
            $jwtManager,
            $this->createMock(AuthMailSenderInterface::class),
            $this->loginService,
            $this->createStub(EntityManagerInterface::class),
        );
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
}
