<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorBackupCodeService;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * The method by mail over HTTP: set up from the profile, sign in with the mailed code, resend, backup codes, and
 * switching it off with a code asked for from the profile.
 */
class EmailTwoFactorFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testEmailMethodSignsInWithTheMailedCode(): void
    {
        $enrolled = $this->enrollEmail();

        self::assertCount(8, $enrolled['backupCodes']);
        $status = $this->json('GET', '/api/profile/2fa/status', token: $enrolled['token']);
        self::assertTrue($status['enabled']);
        self::assertSame('email', $status['method']);

        $login = $this->login($enrolled['email']);
        self::assertTrue($login['twoFactorRequired']);
        self::assertSame('email', $login['method']);
        self::assertTrue($login['codeSent']);
        self::assertArrayNotHasKey('token', $login);
        $code = $this->codeFromLastMail();

        $verify = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $login['challenge'],
            'code' => $code,
        ]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $verify);
    }

    public function testResendWithinAMinuteIsRefusedWithRetryAfter(): void
    {
        $enrolled = $this->enrollEmail();
        $login = $this->login($enrolled['email']);

        $resend = $this->json('POST', '/api/auth/2fa/resend', body: ['challenge' => $login['challenge']]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertIsInt($resend['retryAfter']);
        self::assertGreaterThan(0, $resend['retryAfter']);
    }

    public function testResendWithABogusChallengeIsUnauthorized(): void
    {
        $this->json('POST', '/api/auth/2fa/resend', body: ['challenge' => 'bogus']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testSecondLoginWithinAMinuteMailsANewCodeAndTheFirstStopsWorking(): void
    {
        $enrolled = $this->enrollEmail();
        $this->login($enrolled['email']);
        $firstCode = $this->codeFromLastMail();

        $secondLogin = $this->login($enrolled['email']);

        self::assertResponseIsSuccessful();
        self::assertTrue($secondLogin['twoFactorRequired']);
        self::assertTrue($secondLogin['codeSent']);
        self::assertSame(1, $this->countCodeMails());
        $secondCode = $this->codeFromLastMail();

        if ($firstCode !== $secondCode) {
            $this->json('POST', '/api/auth/2fa/verify', body: [
                'challenge' => $secondLogin['challenge'],
                'code' => $firstCode,
            ]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        }

        $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $secondLogin['challenge'],
            'code' => $secondCode,
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testWrongBackupCodeCostsNoAttemptOnTheMailedCode(): void
    {
        $enrolled = $this->enrollEmail();
        $login = $this->login($enrolled['email']);
        $code = $this->codeFromLastMail();

        $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $login['challenge'],
            'code' => '12345-67890',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(0, $this->attemptsOnLatestLoginCode($enrolled['email']));

        $verify = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $login['challenge'],
            'code' => $code,
        ]);
        self::assertArrayHasKey('token', $verify);
    }

    public function testLoginAfterTheHourlyCodeLimitStillGivesAChallengeForABackupCode(): void
    {
        $enrolled = $this->enrollEmail();
        $this->storeEarlierLoginCodes($enrolled['email'], 4);

        $login = $this->login($enrolled['email']);

        self::assertResponseIsSuccessful();
        self::assertTrue($login['twoFactorRequired']);
        self::assertSame('email', $login['method']);
        self::assertFalse($login['codeSent']);
        self::assertSame(0, $this->countCodeMails());

        $verify = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $login['challenge'],
            'code' => $enrolled['backupCodes'][0],
        ]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $verify);
    }

    public function testBackupCodeSignsInOnceWithTheEmailMethod(): void
    {
        $enrolled = $this->enrollEmail();
        $backupCode = $enrolled['backupCodes'][0];

        $first = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $this->login($enrolled['email'])['challenge'],
            'code' => $backupCode,
        ]);
        self::assertArrayHasKey('token', $first);

        $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $this->login($enrolled['email'])['challenge'],
            'code' => $backupCode,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testProfileCodeSwitchesTheEmailMethodOff(): void
    {
        $enrolled = $this->enrollEmail();

        $this->json('POST', '/api/profile/2fa/email/code', token: $enrolled['token']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $disable = $this->json('POST', '/api/profile/2fa/disable', body: [
            'code' => $this->codeFromLastMail(),
        ], token: $enrolled['token']);
        self::assertResponseIsSuccessful();
        self::assertFalse($disable['enabled']);

        $status = $this->json('GET', '/api/profile/2fa/status', token: $enrolled['token']);
        self::assertFalse($status['enabled']);
        self::assertNull($status['method']);
    }

    public function testTheProfileCodeIsADisableCodeWithoutTheLineAboutALogin(): void
    {
        $enrolled = $this->enrollEmail();

        $this->json('POST', '/api/profile/2fa/email/code', token: $enrolled['token']);

        $codeMails = $this->codeMails();
        self::assertCount(1, $codeMails);
        self::assertSame('Je code om tweestapsverificatie uit te zetten', $codeMails[0]->getSubject());
        self::assertStringNotContainsString('Was jij dit niet?', (string) $codeMails[0]->getHtmlBody());
    }

    public function testALoginCodeDoesNotSwitchTheEmailMethodOff(): void
    {
        $enrolled = $this->enrollEmail();
        $this->login($enrolled['email']);

        $this->json('POST', '/api/profile/2fa/disable', body: [
            'code' => $this->codeFromLastMail(),
        ], token: $enrolled['token']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testProfileCodeWithoutAnEmailMethodIsAConflict(): void
    {
        $token = $this->register()['token'];

        $this->json('POST', '/api/profile/2fa/email/code', token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testEmailSetupWhileEnabledIsAConflict(): void
    {
        $enrolled = $this->enrollEmail();

        $this->json('POST', '/api/profile/2fa/email/setup', token: $enrolled['token']);

        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testEmailEnableWithoutSetupIsABadRequest(): void
    {
        $token = $this->register()['token'];

        $this->json('POST', '/api/profile/2fa/email/enable', body: ['code' => '123456'], token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testLoginWhoseCodeCannotBeMailedStillGivesAChallengeForABackupCode(): void
    {
        $this->client->disableReboot();
        ['email' => $email, 'backupCodes' => $backupCodes] = $this->createUserWithConfirmedEmailMethod();
        static::getContainer()->set('mailer.default_transport', $this->failingTransport());

        $login = $this->login($email);

        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('token', $login);
        self::assertTrue($login['twoFactorRequired']);
        self::assertSame('email', $login['method']);
        self::assertFalse($login['codeSent']);

        $verified = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $login['challenge'],
            'code' => strtoupper($backupCodes[0]),
        ]);

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $verified);
    }

    public function testEmailSetupWhoseCodeCannotBeMailedIsServiceUnavailable(): void
    {
        $this->client->disableReboot();
        static::getContainer()->set('mailer.default_transport', $this->failingTransport());
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $user = new User();
        $user->setEmail(sprintf('email-two-factor-%s@example.com', uniqid()));
        $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setFirstName('Two');
        $user->setLastName('Factor');
        $entityManager->persist($user);
        $entityManager->flush();
        $token = $this->login((string) $user->getEmail())['token'];

        $setup = $this->json('POST', '/api/profile/2fa/email/setup', token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        self::assertSame('The code could not be mailed, try again later', $setup['error']);
    }

    /**
     * @return TransportInterface A mail transport that always fails, as an unreachable mail server does.
     */
    private function failingTransport(): TransportInterface
    {
        return new class implements TransportInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('The mail server is unreachable.');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        };
    }

    /**
     * @return array{email: string, token: string}
     */
    private function register(): array
    {
        $email = sprintf('email-two-factor-%s@example.com', uniqid());

        $data = $this->json('POST', '/api/auth/register', body: [
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => 'Two',
            'lastName' => 'Factor',
        ]);

        return ['email' => $email, 'token' => $data['token']];
    }

    /**
     * @return array{email: string, token: string, backupCodes: list<string>}
     */
    private function enrollEmail(): array
    {
        ['email' => $email, 'token' => $token] = $this->register();

        $this->json('POST', '/api/profile/2fa/email/setup', token: $token);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $enable = $this->json('POST', '/api/profile/2fa/email/enable', body: [
            'code' => $this->codeFromLastMail(),
        ], token: $token);
        self::assertResponseIsSuccessful();

        return ['email' => $email, 'token' => $token, 'backupCodes' => $enable['backupCodes']];
    }

    /**
     * @return array{email: string, backupCodes: list<string>} The address of the new user and its backup codes.
     */
    private function createUserWithConfirmedEmailMethod(): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new User();
        $user->setEmail(sprintf('email-two-factor-%s@example.com', uniqid()));
        $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setFirstName('Two');
        $user->setLastName('Factor');
        $entityManager->persist($user);

        $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)
            ->getTypeByCid(TwoFactorMethodType::EMAIL);
        $setting = new TwoFactorUserSetting($user, $methodType);
        $setting->confirm();
        $entityManager->persist($setting);
        $entityManager->flush();
        $backupCodes = static::getContainer()->get(TwoFactorBackupCodeService::class)->replaceBackupCodesOf($setting);

        return ['email' => (string) $user->getEmail(), 'backupCodes' => $backupCodes];
    }

    /**
     * @return array<string, mixed>
     */
    private function login(string $email): array
    {
        return $this->json('POST', '/api/auth/login', body: ['email' => $email, 'password' => self::PASSWORD]);
    }

    private function codeFromLastMail(): string
    {
        $codeMails = $this->codeMails();
        self::assertNotEmpty($codeMails, 'No code was mailed.');

        $html = (string) $codeMails[array_key_last($codeMails)]->getHtmlBody();
        $matched = preg_match('/class="code">\s*(\d+)\s*</', $html, $matches);
        self::assertSame(1, $matched, 'The mail shows no code.');

        return $matches[1];
    }

    private function countCodeMails(): int
    {
        return count($this->codeMails());
    }

    /**
     * @return list<Email> The mails with a two-factor code sent during the last request.
     */
    private function codeMails(): array
    {
        $codeMails = [];

        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email && str_contains((string) $message->getHtmlBody(), 'class="code"')) {
                $codeMails[] = $message;
            }
        }

        return $codeMails;
    }

    /**
     * Stores login codes made two minutes ago, so together with the setup code they count towards max_per_hour
     * without making the next code too soon.
     *
     * @param string $email The address of the user.
     * @param int    $count How many codes to store.
     */
    private function storeEarlierLoginCodes(string $email, int $count): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $userId = (int) $connection->fetchOne('SELECT id FROM users WHERE email = ?', [$email]);
        $createdAt = new DateTimeImmutable('-2 minutes');

        for ($stored = 0; $stored < $count; $stored++) {
            $connection->insert('two_factor_codes', [
                'user_id' => $userId,
                'purpose' => 'login',
                'code_hash' => str_repeat('0', 64),
                'expires_at' => $createdAt->modify('+10 minutes')->format('Y-m-d H:i:s'),
                'attempts' => 0,
                'created_at' => $createdAt->format('Y-m-d H:i:s'),
            ]);
        }
    }

    private function attemptsOnLatestLoginCode(string $email): int
    {
        $connection = static::getContainer()->get(Connection::class);

        return (int) $connection->fetchOne(
            'SELECT code.attempts FROM two_factor_codes code
             INNER JOIN users user ON user.id = code.user_id
             WHERE user.email = ? AND code.purpose = ?
             ORDER BY code.created_at DESC, code.id DESC LIMIT 1',
            [$email, 'login'],
        );
    }

    /**
     * @param string                    $method The HTTP method.
     * @param string                    $path   The path.
     * @param array<string, mixed>|null $body   The JSON body.
     * @param string|null               $token  The bearer token.
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $body = null, ?string $token = null): array
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = sprintf('Bearer %s', $token);
        }

        $this->client->request($method, $path, [], [], $server, $body !== null ? (string) json_encode($body) : null);

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
