<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorActionException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorCodeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorActionNotConfirmedException;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\TwoFactorNotEnabledException;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUsedConfirmationRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\EmailTwoFactorCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TotpService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorBackupCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorConfirmationService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * Confirming an action with the second factor: a code gives a short-lived proof for that account and that action,
 * accepted once.
 */
class TwoFactorConfirmationServiceTest extends KernelTestCase
{
    private const string ACTION = 'delete-account';

    private Connection $connection;
    private MockClock $clock;
    private TwoFactorConfirmationService $service;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->connection = $container->get(Connection::class);
        $this->clock = new MockClock();
        $this->service = new TwoFactorConfirmationService(
            $container->get(TwoFactorSetupService::class),
            $container->get(EmailTwoFactorCodeService::class),
            $container->get(CredentialEncryptor::class),
            $container->get(TwoFactorUsedConfirmationRepository::class),
            $this->clock,
        );
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement("DELETE FROM users WHERE email LIKE 'confirm-action-%'");

        parent::tearDown();
    }

    public function testATotpCodeGivesAProofThatIsAcceptedOnce(): void
    {
        ['user' => $user, 'secret' => $secret] = $this->createUserWithTotp();

        $this->assertSame(TwoFactorMethodType::TOTP, $this->service->start($user, self::ACTION));
        $token = $this->service->confirm($user, self::ACTION, TOTP::createFromSecret($secret)->now());

        $this->service->assertConfirmed($user, self::ACTION, $token);

        $this->expectException(TwoFactorActionNotConfirmedException::class);
        $this->service->assertConfirmed($user, self::ACTION, $token);
    }

    public function testTheMethodByMailMailsACodeThatConfirms(): void
    {
        $user = $this->createUserWithEmailMethod()['user'];

        $this->assertSame(TwoFactorMethodType::EMAIL, $this->service->start($user, self::ACTION));
        $token = $this->service->confirm($user, self::ACTION, $this->codeFromLastMail());

        $this->service->assertConfirmed($user, self::ACTION, $token);
        $this->addToAssertionCount(1);
    }

    public function testAMailedCodeConfirmsOnlyTheActionItWasStartedFor(): void
    {
        $user = $this->createUserWithEmailMethod()['user'];
        $this->service->start($user, self::ACTION);
        $code = $this->codeFromLastMail();

        try {
            $this->service->confirm($user, 'change_email', $code);
            $this->fail('A code started for another action must be refused.');
        } catch (InvalidTwoFactorCodeException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, (int) $this->connection->fetchOne(
            'SELECT attempts FROM two_factor_codes WHERE user_id = ? ORDER BY id DESC LIMIT 1',
            [$user->getId()],
        ));

        $token = $this->service->confirm($user, self::ACTION, $code);
        $this->service->assertConfirmed($user, self::ACTION, $token);
    }

    public function testALoginCodeDoesNotConfirmAnAction(): void
    {
        $user = $this->createUserWithEmailMethod()['user'];
        $emailCodeService = static::getContainer()->get(EmailTwoFactorCodeService::class);
        $emailCodeService->sendCodeAtOnce($user, TwoFactorPurpose::LOGIN);

        $this->expectException(InvalidTwoFactorCodeException::class);
        $this->service->confirm($user, self::ACTION, $this->codeFromLastMail());
    }

    public function testABackupCodeConfirmsOnce(): void
    {
        ['user' => $user, 'backupCodes' => $backupCodes] = $this->createUserWithEmailMethod();

        $token = $this->service->confirm($user, self::ACTION, $backupCodes[0]);
        $this->service->assertConfirmed($user, self::ACTION, $token);

        $this->expectException(InvalidTwoFactorCodeException::class);
        $this->service->confirm($user, self::ACTION, $backupCodes[0]);
    }

    public function testAWrongCodeIsRefused(): void
    {
        $user = $this->createUserWithTotp()['user'];

        $this->expectException(InvalidTwoFactorCodeException::class);
        $this->service->confirm($user, self::ACTION, '000000');
    }

    public function testWithoutAConfirmedMethodNothingCanBeConfirmed(): void
    {
        $user = $this->createUser();

        try {
            $this->service->start($user, self::ACTION);
            $this->fail('start() should refuse an account without a confirmed method.');
        } catch (TwoFactorNotEnabledException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(TwoFactorNotEnabledException::class);
        $this->service->confirm($user, self::ACTION, '123456');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidActions(): iterable
    {
        yield 'empty' => [''];
        yield 'capitals' => ['Delete'];
        yield 'space' => ['delete account'];
        yield 'too long' => [str_repeat('a', 65)];
    }

    #[DataProvider('invalidActions')]
    public function testAnInvalidActionIsRefused(string $action): void
    {
        $user = $this->createUserWithTotp()['user'];

        $this->expectException(InvalidTwoFactorActionException::class);
        $this->service->start($user, $action);
    }

    public function testTheProofIsForThatActionOnly(): void
    {
        ['user' => $user, 'secret' => $secret] = $this->createUserWithTotp();
        $token = $this->service->confirm($user, self::ACTION, TOTP::createFromSecret($secret)->now());

        $this->expectException(TwoFactorActionNotConfirmedException::class);
        $this->service->assertConfirmed($user, 'change-email', $token);
    }

    public function testTheProofIsForThatAccountOnly(): void
    {
        ['user' => $user, 'secret' => $secret] = $this->createUserWithTotp();
        $otherUser = $this->createUserWithTotp()['user'];
        $token = $this->service->confirm($user, self::ACTION, TOTP::createFromSecret($secret)->now());

        $this->expectException(TwoFactorActionNotConfirmedException::class);
        $this->service->assertConfirmed($otherUser, self::ACTION, $token);
    }

    public function testTheProofExpiresAfterFiveMinutes(): void
    {
        ['user' => $user, 'secret' => $secret] = $this->createUserWithTotp();
        $token = $this->service->confirm($user, self::ACTION, TOTP::createFromSecret($secret)->now());

        $this->clock->sleep(301);

        $this->expectException(TwoFactorActionNotConfirmedException::class);
        $this->service->assertConfirmed($user, self::ACTION, $token);
    }

    public function testATamperedProofIsRefused(): void
    {
        $user = $this->createUserWithTotp()['user'];

        $this->expectException(TwoFactorActionNotConfirmedException::class);
        $this->service->assertConfirmed($user, self::ACTION, 'not-a-token');
    }

    /**
     * @return array{user: User, secret: string}
     */
    private function createUserWithTotp(): array
    {
        $totpService = static::getContainer()->get(TotpService::class);
        $user = $this->createUser();
        $secret = $totpService->generateSecret();
        $setting = $this->confirmMethodFor($user, TwoFactorMethodType::TOTP);
        $setting->setTotpSecret($totpService->encryptSecret($secret));
        $this->entityManager()->flush();

        return ['user' => $user, 'secret' => $secret];
    }

    /**
     * @return array{user: User, backupCodes: list<string>}
     */
    private function createUserWithEmailMethod(): array
    {
        $user = $this->createUser();
        $setting = $this->confirmMethodFor($user, TwoFactorMethodType::EMAIL);
        $backupCodes = static::getContainer()->get(TwoFactorBackupCodeService::class)->replaceBackupCodesOf($setting);

        return ['user' => $user, 'backupCodes' => $backupCodes];
    }

    private function confirmMethodFor(User $user, TwoFactorMethodType $method): TwoFactorUserSetting
    {
        $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)->getTypeByCid($method);
        $setting = new TwoFactorUserSetting($user, $methodType);
        $setting->confirm();
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();

        return $setting;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(sprintf('confirm-action-%s@example.com', uniqid('', true)));
        $user->setPassword('hash');
        $user->setFirstName('Confirm');
        $user->setLastName('Action');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function codeFromLastMail(): string
    {
        $messages = self::getMailerMessages();
        $email = $messages[array_key_last($messages)] ?? null;
        $this->assertInstanceOf(Email::class, $email, 'No code was mailed.');
        $matched = preg_match('/class="code">\s*(\d+)\s*</', (string) $email->getHtmlBody(), $matches);
        $this->assertSame(1, $matched, 'The mail shows no code.');

        return $matches[1];
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
