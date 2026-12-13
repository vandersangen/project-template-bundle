<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * At most 5 attempts at a second factor in 5 minutes (verify_limit); then a 429 with Retry-After, even for the right
 * code. On /api/auth/2fa/verify per account and client IP, on /api/profile/2fa/disable per account.
 */
class TwoFactorVerifyLimitFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';
    private const string ATTACKER_IP = '203.0.113.9';
    private const string OWNER_IP = '198.51.100.4';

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

    public function testWrongCodesFromOneAddressDoNotLockOutTheOwnerOnAnother(): void
    {
        $enrolled = $this->enrollTotp();
        $challenge = $this->login($enrolled['email'])['challenge'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json(
                'POST',
                '/api/auth/2fa/verify',
                body: ['challenge' => $challenge, 'code' => 'zzzzz-zzzzz'],
                clientIp: self::ATTACKER_IP,
            );
        }

        $this->json(
            'POST',
            '/api/auth/2fa/verify',
            body: ['challenge' => $challenge, 'code' => 'zzzzz-zzzzz'],
            clientIp: self::ATTACKER_IP,
        );
        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);

        $verified = $this->json(
            'POST',
            '/api/auth/2fa/verify',
            body: ['challenge' => $this->login($enrolled['email'])['challenge'], 'code' => $enrolled['backupCodes'][0]],
            clientIp: self::OWNER_IP,
        );

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $verified);
    }

    /**
     * Without trusted proxies a forwarded-for header is ignored, so a client cannot claim a new address per attempt.
     */
    public function testAForgedForwardedForHeaderGivesNoNewAttempts(): void
    {
        $enrolled = $this->enrollTotp();
        $challenge = $this->login($enrolled['email'])['challenge'];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', sprintf('192.0.2.%d', $attempt));
            $this->json(
                'POST',
                '/api/auth/2fa/verify',
                body: ['challenge' => $challenge, 'code' => 'zzzzz-zzzzz'],
                clientIp: self::ATTACKER_IP,
            );
        }

        $this->client->setServerParameter('HTTP_X_FORWARDED_FOR', '192.0.2.99');
        $this->json(
            'POST',
            '/api/auth/2fa/verify',
            body: ['challenge' => $challenge, 'code' => $enrolled['backupCodes'][0]],
            clientIp: self::ATTACKER_IP,
        );

        self::assertResponseStatusCodeSame(Response::HTTP_TOO_MANY_REQUESTS);
    }

    public function testWrongLoginCodesDoNotCountTowardsDisable(): void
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

        self::assertResponseIsSuccessful();
    }

    public function testDisableIsRefusedWithRetryAfterAfterFiveWrongCodes(): void
    {
        $enrolled = $this->enrollTotp();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->json('POST', '/api/profile/2fa/disable', body: ['code' => 'zzzzz-zzzzz'], token: $enrolled['token']);
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        }

        $this->json(
            'POST',
            '/api/profile/2fa/disable',
            body: ['code' => $enrolled['backupCodes'][0]],
            token: $enrolled['token'],
            clientIp: self::OWNER_IP,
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
     * @param string                    $method   The HTTP method.
     * @param string                    $path     The path.
     * @param array<string, mixed>|null $body     The JSON body.
     * @param string|null               $token    The bearer token.
     * @param string|null               $clientIp The IP the request comes from, or null for the default.
     *
     * @return array<string, mixed>
     */
    private function json(
        string $method,
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?string $clientIp = null,
    ): array {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($clientIp !== null) {
            $server['REMOTE_ADDR'] = $clientIp;
        }

        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = sprintf('Bearer %s', $token);
        }

        $this->client->request($method, $path, [], [], $server, $body !== null ? (string) json_encode($body) : null);

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
