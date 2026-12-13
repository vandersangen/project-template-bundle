<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * At most 5 attempts at a second factor per account in 5 minutes (verify_limit), on /api/auth/2fa/verify and on
 * /api/profile/2fa/disable together; then a 429 with Retry-After, even for the right code.
 */
class TwoFactorVerifyLimitFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testVerifyIsRefusedWithRetryAfterAfterFiveWrongCodes(): void
    {
        $enrolled = $this->enrollTotp();
        $challenge = $this->login($enrolled['email'])['challenge'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json('POST', '/api/auth/2fa/verify', body: ['challenge' => $challenge, 'code' => 'zzzzz-zzzzz']);
            self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        }

        $refused = $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $challenge,
            'code' => $enrolled['backupCodes'][0],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertSame('Too many attempts, try again later', $refused['error']);
        self::assertGreaterThan(0, $refused['retryAfter']);
        self::assertSame((string) $refused['retryAfter'], $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testANewLoginGivesNoNewAttempts(): void
    {
        $enrolled = $this->enrollTotp();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json('POST', '/api/auth/2fa/verify', body: [
                'challenge' => $this->login($enrolled['email'])['challenge'],
                'code' => 'zzzzz-zzzzz',
            ]);
        }

        $this->json('POST', '/api/auth/2fa/verify', body: [
            'challenge' => $this->login($enrolled['email'])['challenge'],
            'code' => $enrolled['backupCodes'][0],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testDisableCountsAgainstTheSameLimit(): void
    {
        $enrolled = $this->enrollTotp();
        $challenge = $this->login($enrolled['email'])['challenge'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json('POST', '/api/auth/2fa/verify', body: ['challenge' => $challenge, 'code' => 'zzzzz-zzzzz']);
        }

        $this->json(
            'POST',
            '/api/profile/2fa/disable',
            body: ['code' => $enrolled['backupCodes'][0]],
            token: $enrolled['token'],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
        self::assertResponseHasHeader('Retry-After');
    }

    /**
     * @return array{email: string, token: string, backupCodes: list<string>}
     */
    private function enrollTotp(): array
    {
        $email = sprintf('verify-limit-%s@example.nl', uniqid());
        $token = $this->json('POST', '/api/auth/register', body: [
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => 'Verify',
            'lastName' => 'Limit',
        ])['token'];
        $setup = $this->json('POST', '/api/profile/2fa/setup', token: $token);
        $enable = $this->json('POST', '/api/profile/2fa/enable', body: [
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ], token: $token);
        self::assertResponseIsSuccessful();

        return ['email' => $email, 'token' => $token, 'backupCodes' => $enable['backupCodes']];
    }

    /**
     * @return array<string, mixed>
     */
    private function login(string $email): array
    {
        return $this->json('POST', '/api/auth/login', body: ['email' => $email, 'password' => self::PASSWORD]);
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
