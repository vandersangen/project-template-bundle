<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorResetService;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * A user type whose mode is required (the test kernel's `member`, an address starting with `required-`) must set up
 * a method before the login hands out a token; the setup runs on a setup challenge, never on a token.
 */
class RequiredTwoFactorFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testRegisterAsksForASetupAndGivesNoToken(): void
    {
        $register = $this->json('POST', '/api/auth/register', body: [
            'email' => sprintf('required-%s@example.nl', uniqid()),
            'password' => self::PASSWORD,
            'firstName' => 'Required',
            'lastName' => 'Member',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertTrue($register['twoFactorSetupRequired']);
        self::assertIsString($register['challenge']);
        self::assertSame(['totp', 'email'], $register['methods']);
        self::assertArrayNotHasKey('token', $register);
    }

    public function testRegisterChallengeSetsUpAMethodAndGivesAToken(): void
    {
        $challenge = $this->json('POST', '/api/auth/register', body: [
            'email' => sprintf('required-%s@example.nl', uniqid()),
            'password' => self::PASSWORD,
            'firstName' => 'Required',
            'lastName' => 'Member',
        ])['challenge'];

        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);
        $confirm = $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $confirm);
    }

    public function testLoginAsksForASetupAndGivesNoToken(): void
    {
        $login = $this->login($this->register());

        self::assertResponseIsSuccessful();
        self::assertTrue($login['twoFactorSetupRequired']);
        self::assertIsString($login['challenge']);
        self::assertSame(['totp', 'email'], $login['methods']);
        self::assertArrayNotHasKey('token', $login);
    }

    public function testSetupChallengeIsNoBearerToken(): void
    {
        $challenge = $this->login($this->register())['challenge'];

        $this->json('GET', '/api/profile/2fa/status', token: $challenge);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testSetupChallengeIsRefusedOnVerify(): void
    {
        $challenge = $this->login($this->register())['challenge'];

        $this->json('POST', '/api/auth/2fa/verify', body: ['challenge' => $challenge, 'code' => '123456']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTotpSetupWithTheChallengeGivesATokenAndBackupCodes(): void
    {
        $email = $this->register();
        $challenge = $this->login($email)['challenge'];

        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);
        self::assertResponseIsSuccessful();
        self::assertSame('totp', $setup['method']);
        self::assertStringStartsWith('otpauth://totp/', $setup['otpauthUri']);

        $confirm = $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $confirm);
        self::assertArrayHasKey('user', $confirm);
        self::assertCount(8, $confirm['backupCodes']);

        $nextLogin = $this->login($email);
        self::assertTrue($nextLogin['twoFactorRequired']);
        self::assertSame('totp', $nextLogin['method']);
        self::assertArrayNotHasKey('twoFactorSetupRequired', $nextLogin);
    }

    public function testEmailSetupWithTheChallengeConfirmsWithTheMailedCode(): void
    {
        $challenge = $this->login($this->register())['challenge'];

        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'email']);
        self::assertResponseIsSuccessful();
        self::assertSame(['method' => 'email'], $setup);

        $confirm = $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => $this->codeFromLastMail(),
        ]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $confirm);
        self::assertCount(8, $confirm['backupCodes']);
    }

    public function testConfirmWithAWrongCodeIsUnauthorized(): void
    {
        $challenge = $this->login($this->register())['challenge'];
        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);

        $this->json('POST', '/api/auth/2fa/setup/confirm', body: ['challenge' => $challenge, 'code' => '000000']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testSetupWithABogusChallengeIsUnauthorized(): void
    {
        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => 'bogus', 'method' => 'totp']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testSetupWithAnUnknownMethodIsABadRequest(): void
    {
        $challenge = $this->login($this->register())['challenge'];

        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'sms']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testLoginChallengeIsRefusedOnSetup(): void
    {
        $email = $this->register();
        $challenge = $this->login($email)['challenge'];
        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);
        $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);
        $loginChallenge = $this->login($email)['challenge'];

        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $loginChallenge, 'method' => 'totp']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTokenOfARequiredUserWithAMethodIsRefreshed(): void
    {
        $enrolled = $this->enrollTotp();

        $this->json('GET', '/api/profile/2fa/status', token: $enrolled['token']);

        self::assertResponseIsSuccessful();
        self::assertResponseHasHeader('X-Auth-Token');
    }

    public function testTokenOfARequiredUserIsNotRefreshedAfterDisable(): void
    {
        $enrolled = $this->enrollTotp();

        $this->json(
            'POST',
            '/api/profile/2fa/disable',
            body: ['code' => $enrolled['backupCodes'][0]],
            token: $enrolled['token'],
        );
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('X-Auth-Token');

        $this->json('GET', '/api/profile/2fa/status', token: $enrolled['token']);

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('X-Auth-Token');
    }

    public function testTokenOfARequiredUserIsNotRefreshedAfterReset(): void
    {
        $enrolled = $this->enrollTotp();
        $user = static::getContainer()->get(UserService::class)->findByEmail($enrolled['email']);
        self::assertNotNull($user);
        static::getContainer()->get(TwoFactorResetService::class)->resetTwoFactorOf($user);

        $this->json('GET', '/api/profile/2fa/status', token: $enrolled['token']);

        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('X-Auth-Token');
    }

    /**
     * @return array{email: string, token: string, backupCodes: list<string>}
     */
    private function enrollTotp(): array
    {
        $email = $this->register();
        $challenge = $this->login($email)['challenge'];
        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);
        $confirm = $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ]);
        self::assertResponseIsSuccessful();

        return ['email' => $email, 'token' => $confirm['token'], 'backupCodes' => $confirm['backupCodes']];
    }

    private function register(): string
    {
        $email = sprintf('required-%s@example.nl', uniqid());

        $this->json('POST', '/api/auth/register', body: [
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => 'Required',
            'lastName' => 'Member',
        ]);

        return $email;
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
        $html = null;

        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email && str_contains((string) $message->getHtmlBody(), 'class="code"')) {
                $html = (string) $message->getHtmlBody();
            }
        }

        self::assertNotNull($html, 'No code was mailed.');
        $matched = preg_match('/class="code">\s*(\d+)\s*</', $html, $matches);
        self::assertSame(1, $matched, 'The mail shows no code.');

        return $matches[1];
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
