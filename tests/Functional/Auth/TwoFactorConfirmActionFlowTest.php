<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorConfirmationService;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * Confirming an action over HTTP: POST /api/profile/2fa/confirm/start and POST /api/profile/2fa/confirm.
 */
class TwoFactorConfirmActionFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';
    private const string ACTION = 'delete-account';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testATotpCodeGivesAProofTheProjectAcceptsOnce(): void
    {
        $enrolled = $this->enrollTotp();

        $start = $this->json('POST', '/api/profile/2fa/confirm/start', ['action' => self::ACTION], $enrolled['token']);
        self::assertResponseIsSuccessful();
        self::assertSame(['method' => 'totp'], $start);

        $confirmed = $this->json('POST', '/api/profile/2fa/confirm', [
            'action' => self::ACTION,
            'code' => $this->nextTotpCodeOf($enrolled['secret']),
        ], $enrolled['token']);
        self::assertResponseIsSuccessful();
        self::assertIsString($confirmed['confirmationToken']);

        $user = static::getContainer()->get(UserService::class)->findByEmail($enrolled['email']);
        self::assertNotNull($user);
        static::getContainer()->get(TwoFactorConfirmationService::class)
            ->assertConfirmed($user, self::ACTION, $confirmed['confirmationToken']);
    }

    public function testTheMethodByMailMailsACodeThatConfirms(): void
    {
        $token = $this->enrollEmail();

        $start = $this->json('POST', '/api/profile/2fa/confirm/start', ['action' => self::ACTION], $token);
        self::assertResponseIsSuccessful();
        self::assertSame(['method' => 'email'], $start);

        $confirmed = $this->json('POST', '/api/profile/2fa/confirm', [
            'action' => self::ACTION,
            'code' => $this->codeFromLastMail(),
        ], $token);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('confirmationToken', $confirmed);
    }

    public function testWithoutAConfirmedMethodItIsAConflict(): void
    {
        $token = $this->register()['token'];
        $notEnabled = ['error' => 'Two-factor authentication is not enabled'];

        $this->assertSame(
            $notEnabled,
            $this->json('POST', '/api/profile/2fa/confirm/start', ['action' => self::ACTION], $token),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);

        $this->assertSame(
            $notEnabled,
            $this->json('POST', '/api/profile/2fa/confirm', ['action' => self::ACTION, 'code' => '123456'], $token),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
    }

    public function testAnInvalidActionIsABadRequest(): void
    {
        $token = $this->enrollTotp()['token'];
        $invalidAction = ['error' => 'A valid action is required'];

        $this->assertSame($invalidAction, $this->json('POST', '/api/profile/2fa/confirm/start', [], $token));
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $this->assertSame(
            $invalidAction,
            $this->json('POST', '/api/profile/2fa/confirm', ['action' => 'Delete it', 'code' => '123456'], $token),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testAMissingOrWrongCodeIsABadRequest(): void
    {
        $token = $this->enrollTotp()['token'];

        $this->assertSame(
            ['error' => 'Code is required'],
            $this->json('POST', '/api/profile/2fa/confirm', ['action' => self::ACTION], $token),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $wrongCode = ['action' => self::ACTION, 'code' => 'zzzzz-zzzzz'];
        $answer = $this->json('POST', '/api/profile/2fa/confirm', $wrongCode, $token);
        $this->assertSame(['error' => 'Invalid code'], $answer);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testConfirmCountsAgainstTheVerifyLimit(): void
    {
        $enrolled = $this->enrollTotp();
        $body = ['action' => self::ACTION, 'code' => 'zzzzz-zzzzz'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json('POST', '/api/profile/2fa/confirm', $body, $enrolled['token']);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        }

        $refused = $this->json('POST', '/api/profile/2fa/confirm', [
            'action' => self::ACTION,
            'code' => $this->nextTotpCodeOf($enrolled['secret']),
        ], $enrolled['token']);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame('Too many attempts, try again later', $refused['error']);
        self::assertSame((string) $refused['retryAfter'], $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testTheTotpCodeThatSwitchedTwoFactorOnDoesNotConfirmAnAction(): void
    {
        $enrolled = $this->enrollTotp();

        $refused = $this->json('POST', '/api/profile/2fa/confirm', [
            'action' => self::ACTION,
            'code' => $enrolled['enableCode'],
        ], $enrolled['token']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        self::assertArrayNotHasKey('confirmationToken', $refused);
    }

    public function testACallerWhoIsNotSignedInIsRefused(): void
    {
        $this->json('POST', '/api/profile/2fa/confirm/start', ['action' => self::ACTION]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * @return array{email: string, token: string}
     */
    private function register(): array
    {
        $email = sprintf('confirm-action-flow-%s@example.com', uniqid());
        $data = $this->json('POST', '/api/auth/register', [
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => 'Confirm',
            'lastName' => 'Action',
        ]);

        return ['email' => $email, 'token' => (string) $data['token']];
    }

    /**
     * @return array{email: string, token: string, secret: string, enableCode: string}
     */
    private function enrollTotp(): array
    {
        ['email' => $email, 'token' => $token] = $this->register();
        $setup = $this->json('POST', '/api/profile/2fa/setup', null, $token);
        $enableCode = TOTP::createFromSecret($setup['secret'])->now();
        $this->json('POST', '/api/profile/2fa/enable', ['code' => $enableCode], $token);
        self::assertResponseIsSuccessful();

        return ['email' => $email, 'token' => $token, 'secret' => $setup['secret'], 'enableCode' => $enableCode];
    }

    /**
     * A code of the next time step: still accepted (one period of drift), and later than the step of the code that
     * switched two-factor on, also when the clock moved on to the next step in between.
     */
    private function nextTotpCodeOf(string $secret): string
    {
        $totp = TOTP::createFromSecret($secret);

        return $totp->at(time() + $totp->getPeriod());
    }

    private function enrollEmail(): string
    {
        $token = $this->register()['token'];
        $this->json('POST', '/api/profile/2fa/email/setup', null, $token);
        $this->json('POST', '/api/profile/2fa/email/enable', ['code' => $this->codeFromLastMail()], $token);
        self::assertResponseIsSuccessful();

        return $token;
    }

    private function codeFromLastMail(): string
    {
        $messages = self::getMailerMessages();
        $email = $messages[array_key_last($messages)] ?? null;
        self::assertInstanceOf(Email::class, $email, 'No code was mailed.');
        $matched = preg_match('/class="code">\s*(\d+)\s*</', (string) $email->getHtmlBody(), $matches);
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
