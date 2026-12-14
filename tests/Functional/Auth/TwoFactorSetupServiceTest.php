<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use OTPHP\TOTP;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorAttemptsException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorMethodNotAllowedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorSetupNotStartedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\DefaultTwoFactorCodeMailRenderer;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorBackupCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUserSettingRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\EmailTwoFactorCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorAttemptLimiterService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorBackupCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TotpService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorPolicyService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorResetService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSubjectService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailService;
use VanDerSangen\ProjectTemplateBundle\Queue\Service\QueueService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class TwoFactorSetupServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TwoFactorUserSettingRepository $settingRepository;
    private TwoFactorBackupCodeService $backupCodeService;
    private TwoFactorCodeRepository $codeRepository;
    private MockClock $clock;
    private TotpService $totpService;
    private EmailTwoFactorCodeService $emailCodeService;
    private TwoFactorAttemptLimiterService $attemptLimiterService;

    /**
     * @var list<Email>
     */
    private array $sentEmails = [];

    /**
     * @var list<int>
     */
    private array $userIds = [];

    /**
     * @var list<int>
     */
    private array $superAdminUserIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->settingRepository = $container->get(TwoFactorUserSettingRepository::class);
        $this->codeRepository = $container->get(TwoFactorCodeRepository::class);
        $this->clock = new MockClock('2026-12-12 10:00:00');
        $this->attemptLimiterService = new TwoFactorAttemptLimiterService(
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            ['limit' => 5, 'interval' => '5 minutes'],
            ['limit' => 30, 'interval' => '1 hour'],
        );

        $credentialEncryptor = new CredentialEncryptor('two-factor-setup-test-secret');
        $this->totpService = new TotpService($credentialEncryptor, $this->clock);
        $this->backupCodeService = new TwoFactorBackupCodeService(
            $container->get(TwoFactorBackupCodeRepository::class),
            $credentialEncryptor,
            $this->clock,
        );
        $this->emailCodeService = $this->emailCodeService($credentialEncryptor, $container->get(MailRepository::class));
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }

        foreach ($this->superAdminUserIds as $superAdminUserId) {
            $this->connection->executeStatement('DELETE FROM super_admin_users WHERE id = ?', [$superAdminUserId]);
        }

        parent::tearDown();
    }

    public function testAFailureWhileConfirmingRollsBackAndClosesTheEntityManager(): void
    {
        $user = $this->createUser();
        $backupCodeRepository = $this->createMock(TwoFactorBackupCodeRepository::class);
        $backupCodeRepository->method('saveAll')->willThrowException(new RuntimeException('Disk full.'));
        $this->backupCodeService = new TwoFactorBackupCodeService(
            $backupCodeRepository,
            new CredentialEncryptor('two-factor-setup-test-secret'),
            $this->clock,
        );
        $service = $this->service();
        $start = $service->startSetup($user, TwoFactorMethodType::TOTP);

        try {
            $service->confirmSetup($user, $this->totpCodeOf((string) $start->secret));
            $this->fail('Expected the failure to come through.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Disk full.', $exception->getMessage());
        }

        $this->assertFalse($this->connection->isTransactionActive());
        $this->assertFalse($this->entityManager->isOpen());
        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_user_settings WHERE user_id = ? AND confirmed_at IS NOT NULL',
            [$user->getId()],
        ));
    }

    public function testTotpSetupConfirmedWithACurrentCodeGivesEightBackupCodes(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $start = $service->startSetup($user, TwoFactorMethodType::TOTP);

        $this->assertSame(TwoFactorMethodType::TOTP, $start->method);
        $this->assertNotNull($start->secret);
        $this->assertStringStartsWith('otpauth://totp/', (string) $start->otpauthUri);
        $this->assertStringContainsString('Test%20Issuer', (string) $start->otpauthUri);
        $this->assertNull($service->findConfirmedSettingOf($user));

        $backupCodes = $service->confirmSetup($user, $this->totpCodeOf((string) $start->secret));

        $this->assertCount(8, $backupCodes);
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);
        $this->assertSame(TwoFactorMethodType::TOTP, $setting->getMethod());
        $this->assertSame(8, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ? AND used_at IS NULL',
            [$setting->getId()],
        ));
    }

    public function testEmailSetupConfirmedWithTheMailedCode(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $start = $service->startSetup($user, TwoFactorMethodType::EMAIL);

        $this->assertSame(TwoFactorMethodType::EMAIL, $start->method);
        $this->assertNull($start->secret);
        $this->assertNull($start->otpauthUri);
        $this->assertCount(1, $this->sentEmails);
        $this->assertNotNull($this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::SETUP));

        $backupCodes = $service->confirmSetup($user, $this->codeFromLastMail());

        $this->assertCount(8, $backupCodes);
        $this->assertSame(TwoFactorMethodType::EMAIL, $service->findConfirmedSettingOf($user)?->getMethod());
    }

    public function testEmailSetupWithoutAnAddressThrowsAndStoresNothing(): void
    {
        $superAdminUser = $this->newSuperAdminUserWithoutEmail();

        try {
            $this->service()->startSetup($superAdminUser, TwoFactorMethodType::EMAIL);
            $this->fail('Expected a NoTwoFactorEmailAddressException.');
        } catch (NoTwoFactorEmailAddressException) {
            $this->assertNull($this->settingRepository->findSettingOf($superAdminUser));
        }
    }

    public function testWrongCodeOnConfirmThrowsAndLeavesTheMethodUnconfirmed(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->startSetup($user, TwoFactorMethodType::TOTP);

        try {
            $service->confirmSetup($user, 'abcdef');
            $this->fail('Expected an InvalidTwoFactorCodeException.');
        } catch (InvalidTwoFactorCodeException) {
            $this->assertNull($service->findConfirmedSettingOf($user));
        }
    }

    public function testConfirmWithoutAStartedSetupThrows(): void
    {
        $this->expectException(TwoFactorSetupNotStartedException::class);

        $this->service()->confirmSetup($this->createUser(), '123456');
    }

    public function testStartWhileAMethodIsConfirmedThrows(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $this->enrollTotp($service, $user);

        $this->expectException(LogicException::class);

        $service->startSetup($user, TwoFactorMethodType::EMAIL);
    }

    public function testStartWhileTheModeIsOffThrowsAndStoresNothing(): void
    {
        $user = $this->createUser();

        foreach ([TwoFactorMethodType::TOTP, TwoFactorMethodType::EMAIL] as $method) {
            try {
                $this->service('off')->startSetup($user, $method);
                $this->fail('Expected a TwoFactorNotAvailableException.');
            } catch (TwoFactorNotAvailableException) {
                $this->assertNull($this->settingRepository->findSettingOf($user));
                $this->assertCount(0, $this->sentEmails);
            }
        }
    }

    public function testStartingAMethodThatIsNotAllowedThrowsAndStoresNothing(): void
    {
        $user = $this->createUser();

        try {
            $this->service('optional', ['totp'])->startSetup($user, TwoFactorMethodType::EMAIL);
            $this->fail('Expected a TwoFactorMethodNotAllowedException.');
        } catch (TwoFactorMethodNotAllowedException) {
            $this->assertNull($this->settingRepository->findSettingOf($user));
            $this->assertCount(0, $this->sentEmails);
        }

        $start = $this->service('optional', ['totp'])->startSetup($user, TwoFactorMethodType::TOTP);

        $this->assertNotNull($start->secret);
    }

    public function testAConfirmedMethodThatIsNoLongerAllowedStillProvesTheSecondFactor(): void
    {
        $user = $this->createUser();
        $secret = $this->enrollTotp($this->service(), $user)['secret'];
        $service = $this->service('optional', ['email']);
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);
        $this->clock->sleep(30);

        $this->assertTrue($service->verifySecondFactor(
            $user,
            $setting,
            $this->totpCodeOf($secret),
            TwoFactorPurpose::LOGIN,
        ));
    }

    public function testStartingAgainReplacesAnUnconfirmedMethod(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->startSetup($user, TwoFactorMethodType::TOTP);

        $service->startSetup($user, TwoFactorMethodType::EMAIL);

        $this->assertSame(TwoFactorMethodType::EMAIL, $this->settingRepository->findSettingOf($user)?->getMethod());
        $this->assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_user_settings WHERE user_id = ?',
            [$user->getId()],
        ));
    }

    public function testDisableWithABackupCodeRemovesTheMethod(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $backupCodes = $this->enrollTotp($service, $user)['backupCodes'];

        $this->assertFalse($service->disable($user, 'zzzzz-zzzzz'));
        $this->assertNotNull($service->findConfirmedSettingOf($user));

        $this->assertTrue($service->disable($user, $backupCodes[0]));
        $this->assertNull($this->settingRepository->findSettingOf($user));
    }

    public function testABackupCodeWorksOnceAndLeavesNoChangeForALaterFlush(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $backupCodes = $this->enrollTotp($service, $user)['backupCodes'];
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);

        $this->assertTrue($service->verifySecondFactor($user, $setting, $backupCodes[0], TwoFactorPurpose::LOGIN));
        $this->assertFalse($service->verifySecondFactor($user, $setting, $backupCodes[0], TwoFactorPurpose::LOGIN));

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $this->assertSame([], $unitOfWork->getEntityChangeSet($setting));
        $this->assertSame(7, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ? AND used_at IS NULL',
            [$setting->getId()],
        ));
        $this->assertTrue($service->verifySecondFactor($user, $setting, $backupCodes[1], TwoFactorPurpose::LOGIN));
    }

    public function testATotpCodeWorksOnceAndLeavesNoChangeForALaterFlush(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $secret = $this->enrollTotp($service, $user)['secret'];
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);
        $this->clock->sleep(30);
        $code = $this->totpCodeOf($secret);

        $this->assertTrue($service->verifySecondFactor($user, $setting, $code, TwoFactorPurpose::LOGIN));
        $this->assertFalse($service->verifySecondFactor($user, $setting, $code, TwoFactorPurpose::LOGIN));

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $this->assertSame([], $unitOfWork->getEntityChangeSet($setting));

        $this->clock->sleep(30);

        $this->assertTrue($service->verifySecondFactor(
            $user,
            $setting,
            $this->totpCodeOf($secret),
            TwoFactorPurpose::LOGIN,
        ));
    }

    public function testATotpCodeOfAnEarlierTimeStepIsRefusedOnceALaterOneWasUsed(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $secret = $this->enrollTotp($service, $user)['secret'];
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);
        $this->clock->sleep(60);
        $previousCode = $this->totpCodeOf($secret, -30);

        $this->assertTrue($service->verifySecondFactor(
            $user,
            $setting,
            $this->totpCodeOf($secret),
            TwoFactorPurpose::LOGIN,
        ));

        // Still within the drift of one period, but its time step is before the one just used.
        $this->assertFalse($service->verifySecondFactor($user, $setting, $previousCode, TwoFactorPurpose::LOGIN));
    }

    public function testTheTotpCodeThatConfirmedTheSetupDoesNotSwitchItOff(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $secret = (string) $service->startSetup($user, TwoFactorMethodType::TOTP)->secret;
        $code = $this->totpCodeOf($secret);
        $service->confirmSetup($user, $code);

        $this->assertFalse($service->disable($user, $code));
        $this->assertNotNull($service->findConfirmedSettingOf($user));
    }

    public function testOfTwoClaimsOfTheSameTimeStepOnlyTheFirstSucceeds(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $this->enrollTotp($service, $user);
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);
        $timeStep = intdiv($this->clock->now()->getTimestamp(), 30) + 1;

        $this->assertTrue($this->settingRepository->claimTotpTimeStepOnce($setting, $timeStep));
        $this->assertFalse($this->settingRepository->claimTotpTimeStepOnce($setting, $timeStep));
        $this->assertFalse($this->settingRepository->claimTotpTimeStepOnce($setting, $timeStep - 1));
        $this->assertSame($timeStep, (int) $this->connection->fetchOne(
            'SELECT last_totp_step FROM two_factor_user_settings WHERE id = ?',
            [$setting->getId()],
        ));
    }

    public function testAfterTheVerifyLimitEvenTheRightCodeIsRefusedUntilTheWaitIsOver(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $backupCodes = $this->enrollTotp($service, $user)['backupCodes'];
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertFalse($service->verifySecondFactor($user, $setting, 'zzzzz-zzzzz', TwoFactorPurpose::LOGIN));
        }

        try {
            $service->verifySecondFactor($user, $setting, $backupCodes[0], TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TooManyTwoFactorAttemptsException.');
        } catch (TooManyTwoFactorAttemptsException $exception) {
            $this->assertGreaterThan(0, $exception->retryAfterSeconds);
        }

        // The refused attempt did not use the backup code up.
        $this->assertSame(8, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ? AND used_at IS NULL',
            [$setting->getId()],
        ));
    }

    public function testTheVerifyLimitCountsDisableToo(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $backupCodes = $this->enrollTotp($service, $user)['backupCodes'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertFalse($service->disable($user, '000000'));
        }

        $this->expectException(TooManyTwoFactorAttemptsException::class);

        $service->disable($user, $backupCodes[0]);
    }

    public function testARightCodeStartsTheCountAgain(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $backupCodes = $this->enrollTotp($service, $user)['backupCodes'];
        $setting = $service->findConfirmedSettingOf($user);
        $this->assertNotNull($setting);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $service->verifySecondFactor($user, $setting, 'zzzzz-zzzzz', TwoFactorPurpose::LOGIN);
        }

        $this->assertTrue($service->verifySecondFactor($user, $setting, $backupCodes[0], TwoFactorPurpose::LOGIN));

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $service->verifySecondFactor($user, $setting, 'zzzzz-zzzzz', TwoFactorPurpose::LOGIN);
        }

        $this->assertTrue($service->verifySecondFactor($user, $setting, $backupCodes[1], TwoFactorPurpose::LOGIN));
    }

    public function testDisableTotpWithACurrentCode(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $secret = $this->enrollTotp($service, $user)['secret'];
        $this->clock->sleep(30);

        $this->assertTrue($service->disable($user, $this->totpCodeOf($secret)));
        $this->assertNull($this->settingRepository->findSettingOf($user));
    }

    public function testDisableEmailNeedsADisableCodeNotASetupOrLoginCode(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->startSetup($user, TwoFactorMethodType::EMAIL);
        $service->confirmSetup($user, $this->codeFromLastMail());

        $this->clock->sleep(61);
        $this->emailCodeService->sendCode($user, TwoFactorPurpose::SETUP);
        $this->assertFalse($service->disable($user, $this->codeFromLastMail()));

        $this->emailCodeService->sendCode($user, TwoFactorPurpose::LOGIN);
        $this->assertFalse($service->disable($user, $this->codeFromLastMail()));

        $service->sendDisableCode($user);
        $this->assertTrue($service->disable($user, $this->codeFromLastMail()));
        $this->assertNull($this->settingRepository->findSettingOf($user));
    }

    public function testWrongBackupCodeOnDisableCostsNoAttemptOnTheMailedCode(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->startSetup($user, TwoFactorMethodType::EMAIL);
        $service->confirmSetup($user, $this->codeFromLastMail());
        $this->emailCodeService->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertFalse($service->disable($user, '12345-67890'));

        $this->entityManager->clear();
        $loginCode = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::LOGIN);
        $this->assertSame(0, $loginCode?->getAttempts());
    }

    public function testDisableWithoutAConfirmedMethodReturnsFalse(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $start = $service->startSetup($user, TwoFactorMethodType::TOTP);

        $this->assertFalse($service->disable($user, $this->totpCodeOf((string) $start->secret)));
    }

    public function testResetRemovesMethodAndCodes(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->startSetup($user, TwoFactorMethodType::EMAIL);
        $service->confirmSetup($user, $this->codeFromLastMail());
        $this->emailCodeService->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->resetService()->resetTwoFactorOf($user);

        $this->assertNull($this->settingRepository->findSettingOf($user));
        $this->assertSame(0, $this->codeRepository->countCodesOfSince($user, $this->clock->now()->modify('-1 year')));
    }

    public function testSubjectServiceFindsBothOwnerTypes(): void
    {
        $user = $this->createUser();
        $superAdminUser = $this->createSuperAdminUser();
        $subjectService = static::getContainer()->get(TwoFactorSubjectService::class);

        $this->assertSame($user, $subjectService->findSubject(TwoFactorOwnerType::USER, (int) $user->getId()));
        $this->assertSame(
            $superAdminUser,
            $subjectService->findSubject(TwoFactorOwnerType::SUPER_ADMIN, (int) $superAdminUser->getId()),
        );
        $this->assertNull($subjectService->findSubject(TwoFactorOwnerType::USER, PHP_INT_MAX));
    }

    /**
     * @param TwoFactorSetupService $service The service under test.
     * @param User                  $user    The user to enroll.
     *
     * @return array{secret: string, backupCodes: list<string>} The TOTP secret and the backup codes.
     */
    private function enrollTotp(TwoFactorSetupService $service, User $user): array
    {
        $secret = (string) $service->startSetup($user, TwoFactorMethodType::TOTP)->secret;
        $backupCodes = $service->confirmSetup($user, $this->totpCodeOf($secret));

        return ['secret' => $secret, 'backupCodes' => $backupCodes];
    }

    /**
     * @param string             $mode    The two-factor mode of the account's user type.
     * @param array<int, string> $methods The methods the project allows.
     */
    private function service(string $mode = 'optional', array $methods = ['totp', 'email']): TwoFactorSetupService
    {
        return new TwoFactorSetupService(
            $this->settingRepository,
            static::getContainer()->get(TwoFactorMethodTypeRepository::class),
            $this->backupCodeService,
            $this->totpService,
            $this->emailCodeService,
            $this->resetService(),
            $this->policyService($mode, $methods),
            $this->attemptLimiterService,
            $this->entityManager,
            'Test Issuer',
        );
    }

    /**
     * @param string             $mode    The two-factor mode of the one user type, `default`.
     * @param array<int, string> $methods The methods the project allows.
     */
    private function policyService(string $mode, array $methods = ['totp', 'email']): TwoFactorPolicyService
    {
        $userTypeResolver = $this->createStub(TwoFactorUserTypeResolverInterface::class);
        $userTypeResolver->method('resolveUserTypeOf')->willReturn('default');

        return new TwoFactorPolicyService(
            $userTypeResolver,
            ['default' => ['mode' => $mode]],
            $methods,
            [
                'length' => 6,
                'valid_minutes' => 10,
                'max_attempts' => 5,
                'resend_after_seconds' => 60,
                'max_per_hour' => 5,
            ],
        );
    }

    private function resetService(): TwoFactorResetService
    {
        return new TwoFactorResetService($this->settingRepository, $this->codeRepository);
    }

    /**
     * @param CredentialEncryptor $credentialEncryptor Makes the keyed hash of a code.
     * @param MailRepository      $mailRepository      Stores the sent mails.
     */
    private function emailCodeService(
        CredentialEncryptor $credentialEncryptor,
        MailRepository $mailRepository,
    ): EmailTwoFactorCodeService {
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $email): void {
            $this->sentEmails[] = $email;
        });

        $mailService = new MailService(
            $this->createMock(QueueService::class),
            $mailRepository,
            'noreply@example.com',
            $transport,
            new MailEmailFactory(),
        );

        $policyService = $this->policyService('optional');

        return new EmailTwoFactorCodeService(
            $this->codeRepository,
            $policyService,
            $credentialEncryptor,
            $mailService,
            new DefaultTwoFactorCodeMailRenderer(),
            $this->clock,
            $this->entityManager,
        );
    }

    /**
     * @param string $secret        The TOTP secret.
     * @param int    $offsetSeconds Seconds from the time of the mock clock.
     *
     * @return string The TOTP code at the time of the mock clock plus the offset.
     */
    private function totpCodeOf(string $secret, int $offsetSeconds = 0): string
    {
        return TOTP::createFromSecret($secret)->at($this->clock->now()->getTimestamp() + $offsetSeconds);
    }

    private function codeFromLastMail(): string
    {
        $email = $this->sentEmails[array_key_last($this->sentEmails)];
        $matched = preg_match('/class="code">\s*(\d+)\s*</', (string) $email->getHtmlBody(), $matches);
        $this->assertSame(1, $matched, 'The mail shows no code.');

        return $matches[1];
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(sprintf('two-factor-setup-%s@example.com', uniqid('', true)));
        $user->setPassword('hash');
        $user->setFirstName('Two');
        $user->setLastName('Factor');

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    private function createSuperAdminUser(): SuperAdminUser
    {
        $superAdminUser = new SuperAdminUser();
        $superAdminUser->setEmail(sprintf('two-factor-setup-%s@example.com', uniqid('', true)));
        $superAdminUser->setPassword('hash');

        $this->entityManager->persist($superAdminUser);
        $this->entityManager->flush();
        $this->superAdminUserIds[] = (int) $superAdminUser->getId();

        return $superAdminUser;
    }

    /**
     * A stored super admin always has an address (super_admin_users.email is required), so this one is not stored.
     */
    private function newSuperAdminUserWithoutEmail(): SuperAdminUser
    {
        $superAdminUser = new SuperAdminUser();
        $superAdminUser->setPassword('hash');

        return $superAdminUser;
    }
}
