<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorEmailAddressException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TooManyTwoFactorCodesException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeNotSentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorCodeResendTooSoonException;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\DefaultTwoFactorCodeMailRenderer;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\EmailTwoFactorCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorPolicyService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailService;
use VanDerSangen\ProjectTemplateBundle\Queue\Service\QueueService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class EmailTwoFactorCodeServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TwoFactorCodeRepository $codeRepository;
    private MailRepository $mailRepository;
    private CredentialEncryptor $credentialEncryptor;
    private MockClock $clock;

    /**
     * @var list<Email>
     */
    private array $sentEmails = [];

    private bool $mailerFails = false;

    /**
     * @var list<int>
     */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->codeRepository = $container->get(TwoFactorCodeRepository::class);
        $this->mailRepository = $container->get(MailRepository::class);
        $this->credentialEncryptor = new CredentialEncryptor('email-two-factor-code-test-secret');
        $this->clock = new MockClock('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }

        parent::tearDown();
    }

    public function testSendCodeMailsSixDigitsAndStoresOnlyTheHash(): void
    {
        $user = $this->createUser();

        $this->service()->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertCount(1, $this->sentEmails);
        $this->assertSame([$user->getEmail()], array_map(
            static fn ($address): string => $address->getAddress(),
            $this->sentEmails[0]->getTo(),
        ));
        $code = $this->codeFromLastMail();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $stored = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::LOGIN);
        $this->assertNotNull($stored);
        $this->assertNotSame($code, $stored->getCodeHash());
        $this->assertSame(
            $this->credentialEncryptor->keyedHash($code, 'two_factor_code'),
            $stored->getCodeHash(),
        );
        $this->assertEquals(new DateTimeImmutable('2026-12-12 10:10:00'), $stored->getExpiresAt());

        $mail = $this->latestMailTo((string) $user->getEmail());
        $this->assertSame('Je inlogcode', $mail['title']);
        $this->assertStringContainsString('••••••', $mail['body']);
        $this->assertStringNotContainsString($code, $mail['body']);
    }

    public function testVerifyAcceptsTheCodeOnceAndWithSpacesOrDash(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $spaced = substr($code, 0, 3) . ' ' . substr($code, 3);

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $spaced));
        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));

        $this->clock->sleep(61);
        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $dashed = substr($code, 0, 3) . '-' . substr($code, 3);

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $dashed));
    }

    public function testVerifyIsPerPurposeAndRefusesNonDigits(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::SETUP);
        $code = $this->codeFromLastMail();

        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::SETUP, 'abcdef'));

        $stored = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::SETUP);
        $this->assertSame(0, $stored?->getAttempts());
        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::SETUP, $code));
    }

    public function testWrongCodesExpireTheCodeAfterMaxAttempts(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $wrong));
        }

        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
    }

    public function testParallelRequestsWithTheRightCodeSucceedOnlyOnce(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $staleCode = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::LOGIN);
        $this->assertNotNull($staleCode);

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));

        $this->assertNull($staleCode->getUsedAt(), 'The entity in memory is stale, as in a parallel request.');
        $this->assertFalse($this->codeRepository->markUsedOnce($staleCode, $this->clock->now()));
        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
    }

    public function testLastAttemptClaimedTwiceAllowsOneComparison(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $wrong));
        }

        $staleCode = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::LOGIN);
        $this->assertNotNull($staleCode);
        $now = $this->clock->now();

        $this->assertTrue($this->codeRepository->claimAttemptOn($staleCode, 5, $now));
        $this->assertFalse($this->codeRepository->claimAttemptOn($staleCode, 5, $now));
        $this->assertSame(5, (int) $this->connection->fetchOne(
            'SELECT attempts FROM two_factor_codes WHERE id = ?',
            [$staleCode->getId()],
        ));
        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
    }

    public function testRightCodeOnTheLastAttemptIsAccepted(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $wrong));
        }

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
    }

    public function testExpiredCodeIsRefused(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $this->clock->modify('+10 minutes');

        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $code));
    }

    public function testNewCodeInvalidatesThePreviousOne(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $firstCode = $this->codeFromLastMail();
        $this->clock->sleep(61);
        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $secondCode = $this->codeFromLastMail();

        if ($firstCode !== $secondCode) {
            $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $firstCode));
        }

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $secondCode));
    }

    public function testResendWithinIntervalThrows(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $this->clock->sleep(59);

        try {
            $service->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TwoFactorCodeResendTooSoonException.');
        } catch (TwoFactorCodeResendTooSoonException $exception) {
            $this->assertSame(1, $exception->retryAfterSeconds);
        }

        $this->assertCount(1, $this->sentEmails);
    }

    public function testACodeAtOnceSkipsTheWaitAndMakesThePreviousCodeUseless(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $firstCode = $this->codeFromLastMail();
        $this->clock->sleep(1);

        $service->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);
        $secondCode = $this->codeFromLastMail();

        $this->assertCount(2, $this->sentEmails);

        if ($firstCode !== $secondCode) {
            $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::LOGIN, $firstCode));
        }

        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $secondCode));
    }

    public function testACodeAtOnceStillKeepsToTheHourlyLimit(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        for ($code = 1; $code <= 5; $code++) {
            $service->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);
        }

        $this->expectException(TooManyTwoFactorCodesException::class);

        $service->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);
    }

    public function testResendWithinIntervalIsAllowedOnceThePreviousCodeIsUsed(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $this->codeFromLastMail()));
        $this->clock->sleep(10);

        $service->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertCount(2, $this->sentEmails);
    }

    public function testResendWithinIntervalIsAllowedOnceThePreviousCodeHasNoAttemptsLeft(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
        $code = $this->codeFromLastMail();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $service->verifyCode($user, TwoFactorPurpose::LOGIN, $wrong);
        }

        $this->clock->sleep(10);
        $service->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertCount(2, $this->sentEmails);
    }

    public function testUsedCodesStillCountTowardsTheHourlyLimit(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        for ($sent = 1; $sent <= 5; $sent++) {
            $service->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::LOGIN, $this->codeFromLastMail()));
            $this->clock->sleep(1);
        }

        $this->expectException(TooManyTwoFactorCodesException::class);

        $service->sendCode($user, TwoFactorPurpose::LOGIN);
    }

    public function testLimitsAreReadUnderTheLockOfTheAccountSoParallelSendsQueueUp(): void
    {
        $user = $this->createUser();
        $connection = $this->connection;

        $registry = static::getContainer()->get('doctrine');

        $spyRepository = new class ($registry, $connection) extends TwoFactorCodeRepository {
            /**
             * @var list<string>
             */
            public array $calls = [];

            public function __construct(ManagerRegistry $registry, private readonly Connection $connection)
            {
                parent::__construct($registry);
            }

            public function lockOwnerOf(TwoFactorSubject $subject): void
            {
                $this->record('lock');
                parent::lockOwnerOf($subject);
            }

            public function findLatestCodeOf(TwoFactorSubject $subject, TwoFactorPurpose $purpose): ?TwoFactorCode
            {
                $this->record('latest');

                return parent::findLatestCodeOf($subject, $purpose);
            }

            public function countCodesOfSince(TwoFactorSubject $subject, DateTimeImmutable $since): int
            {
                $this->record('count');

                return parent::countCodesOfSince($subject, $since);
            }

            public function save(TwoFactorCode $code): void
            {
                $this->record('save');
                parent::save($code);
            }

            private function record(string $call): void
            {
                $this->calls[] = sprintf('%s:%s', $call, $this->connection->isTransactionActive() ? 'tx' : 'none');
            }
        };

        $this->service($spyRepository)->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertSame(['lock:tx', 'latest:tx', 'count:tx', 'save:tx'], $spyRepository->calls);
        $this->assertFalse($connection->isTransactionActive());
        $this->assertCount(1, $this->sentEmails);
    }

    public function testLockOfTheAccountIsHeldAgainstAParallelTransaction(): void
    {
        $user = $this->createUser();
        $this->connection->beginTransaction();
        $this->codeRepository->lockOwnerOf($user);

        $parallelConnection = DriverManager::getConnection($this->connection->getParams());
        $parallelConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $parallelConnection->executeQuery('SELECT id FROM users WHERE id = ? FOR UPDATE', [$user->getId()]);
            $this->fail('Expected the parallel transaction to wait for the lock.');
        } catch (LockWaitTimeoutException) {
            $this->addToAssertionCount(1);
        } finally {
            $parallelConnection->close();
            $this->connection->rollBack();
        }
    }

    public function testSixthCodeWithinTheHourThrows(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        for ($sent = 1; $sent <= 5; $sent++) {
            $service->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->clock->sleep(61);
        }

        try {
            $service->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TooManyTwoFactorCodesException.');
        } catch (TooManyTwoFactorCodesException $exception) {
            // The first code, sent at 10:00:00, leaves the hour 3600 - 5 * 61 seconds from now.
            $this->assertSame(3295, $exception->retryAfterSeconds);
        }
    }

    public function testNoEmailAddressThrows(): void
    {
        $superAdminUser = $this->newSuperAdminUserWithoutEmail();

        try {
            $this->service()->sendCode($superAdminUser, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a NoTwoFactorEmailAddressException.');
        } catch (NoTwoFactorEmailAddressException) {
            $this->assertCount(0, $this->sentEmails);
            $this->assertNull($this->codeRepository->findLatestCodeOf($superAdminUser, TwoFactorPurpose::LOGIN));
        }
    }

    public function testTransportFailureThrowsCodeNotSent(): void
    {
        $user = $this->createUser();
        $this->mailerFails = true;

        try {
            $this->service()->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TwoFactorCodeNotSentException.');
        } catch (TwoFactorCodeNotSentException $exception) {
            $this->assertInstanceOf(TransportException::class, $exception->getPrevious());
        }
    }

    public function testInvalidAddressThrowsCodeNotSentAndStoresNoPendingMail(): void
    {
        $user = $this->createUser();
        $user->setEmail(sprintf('not an address %s', uniqid()));
        $this->entityManager->flush();

        try {
            $this->service()->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TwoFactorCodeNotSentException.');
        } catch (TwoFactorCodeNotSentException) {
            $this->assertCount(0, $this->sentEmails);
            $this->assertFalse($this->connection->fetchOne(
                'SELECT id FROM mails WHERE receiver LIKE ?',
                ['%' . $user->getEmail() . '%'],
            ));
        }
    }

    public function testCodesOlderThanOneDayAreRemovedOnSend(): void
    {
        $user = $this->createUser();
        $now = $this->clock->now();
        $old = new TwoFactorCode(
            $user,
            TwoFactorPurpose::SETUP,
            str_repeat('a', 64),
            $now->modify('-25 hours'),
            $now->modify('-25 hours +10 minutes'),
        );
        $recent = new TwoFactorCode(
            $user,
            TwoFactorPurpose::SETUP,
            str_repeat('b', 64),
            $now->modify('-23 hours'),
            $now->modify('-23 hours +10 minutes'),
        );
        $this->codeRepository->save($old);
        $this->codeRepository->save($recent);

        $this->service()->sendCode($user, TwoFactorPurpose::LOGIN);

        $this->assertSame(2, $this->codeRepository->countCodesOfSince($user, $now->modify('-1 year')));
    }

    public function testACodeBoundToAContextIsValidForThatContextOnly(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->sendCode($user, TwoFactorPurpose::CONFIRM_ACTION, 'delete-account');
        $code = $this->codeFromLastMail();

        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::CONFIRM_ACTION, $code));
        $this->assertFalse($service->verifyCode($user, TwoFactorPurpose::CONFIRM_ACTION, $code, 'change-email'));
        $this->assertTrue($service->verifyCode($user, TwoFactorPurpose::CONFIRM_ACTION, $code, 'delete-account'));
    }

    public function testACodeWithoutAContextIsNotValidForOne(): void
    {
        $user = $this->createUser();
        $service = $this->service();
        $service->sendCode($user, TwoFactorPurpose::CONFIRM_ACTION);

        $this->assertFalse(
            $service->verifyCode($user, TwoFactorPurpose::CONFIRM_ACTION, $this->codeFromLastMail(), 'delete-account'),
        );
    }

    public function testAFailureWhileStoringACodeRollsBackAndClosesTheEntityManager(): void
    {
        $user = $this->createUser();
        $codeRepository = $this->createMock(TwoFactorCodeRepository::class);
        $codeRepository->method('save')->willThrowException(new RuntimeException('Disk full.'));

        try {
            $this->service($codeRepository)->sendCode($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected the failure to come through.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Disk full.', $exception->getMessage());
        }

        $this->assertFalse($this->connection->isTransactionActive());
        $this->assertFalse($this->entityManager->isOpen());
    }

    public function testARefusalOfALimitRollsBackAndLeavesTheEntityManagerOpen(): void
    {
        $user = $this->createUser();
        $service = $this->service();

        for ($code = 1; $code <= 5; $code++) {
            $service->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);
        }

        try {
            $service->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);
            $this->fail('Expected a TooManyTwoFactorCodesException.');
        } catch (TooManyTwoFactorCodesException) {
            $this->assertFalse($this->connection->isTransactionActive());
        }

        $this->assertTrue($this->entityManager->isOpen());
    }

    private function service(?TwoFactorCodeRepository $codeRepository = null): EmailTwoFactorCodeService
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $email): void {
            if ($this->mailerFails) {
                throw new TransportException('Connection refused.');
            }

            $this->sentEmails[] = $email;
        });

        $mailService = new MailService(
            $this->createMock(QueueService::class),
            $this->mailRepository,
            'noreply@example.com',
            $transport,
            new MailEmailFactory(),
        );

        $policyService = new TwoFactorPolicyService(
            $this->createMock(TwoFactorUserTypeResolverInterface::class),
            ['default' => ['mode' => 'optional']],
            ['totp', 'email'],
            [
                'length' => 6,
                'valid_minutes' => 10,
                'max_attempts' => 5,
                'resend_after_seconds' => 60,
                'max_per_hour' => 5,
            ],
        );

        return new EmailTwoFactorCodeService(
            $codeRepository ?? $this->codeRepository,
            $policyService,
            $this->credentialEncryptor,
            $mailService,
            new DefaultTwoFactorCodeMailRenderer(),
            $this->clock,
            $this->entityManager,
        );
    }

    private function codeFromLastMail(): string
    {
        $email = $this->sentEmails[array_key_last($this->sentEmails)];
        $matched = preg_match('/class="code">\s*(\d+)\s*</', (string) $email->getHtmlBody(), $matches);
        $this->assertSame(1, $matched, 'The mail shows no code.');

        return $matches[1];
    }

    /**
     * @param string $address The receiver.
     *
     * @return array{title: string, body: string} The newest stored mail to the receiver.
     */
    private function latestMailTo(string $address): array
    {
        /** @var array{title: string, body: string} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT title, body FROM mails WHERE receiver LIKE ? ORDER BY id DESC LIMIT 1',
            ['%' . $address . '%'],
        );

        return $row;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(sprintf('email-two-factor-%s@example.com', uniqid('', true)));
        $user->setPassword('hash');
        $user->setFirstName('Two');
        $user->setLastName('Factor');

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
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
