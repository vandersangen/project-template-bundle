<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the methods the project, or the account's user type, allows can be set up: the test kernel's `apponly` type
 * (an address starting with `apponly-`) may only use an app and must set one up, `mailonly` may only use the mail.
 */
class TwoFactorMethodsFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testTheLoginOffersOnlyTheAllowedMethods(): void
    {
        $login = $this->login($this->register('apponly'));

        self::assertResponseIsSuccessful();
        self::assertTrue($login['twoFactorSetupRequired']);
        self::assertSame(['totp'], $login['methods']);
    }

    public function testASetupChallengeCannotSetUpAMethodThatIsNotAllowed(): void
    {
        $challenge = $this->login($this->register('apponly'))['challenge'];

        $refused = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'email']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame('This two-factor method is not available for this account', $refused['error']);
        self::assertEmailCount(0);

        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);

        self::assertResponseIsSuccessful();
    }

    public function testTheProfileCannotSetUpAnAppWhereOnlyTheMailIsAllowed(): void
    {
        $token = $this->login($this->register('mailonly'))['token'];

        $this->json('POST', '/api/profile/2fa/setup', token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testTheProfileCannotSetUpTheMailWhereOnlyAnAppIsAllowed(): void
    {
        $email = $this->register('apponly');
        $challenge = $this->login($email)['challenge'];
        $setup = $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);
        $token = $this->json('POST', '/api/auth/2fa/setup/confirm', body: [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret($setup['secret'])->now(),
        ])['token'];

        $this->json('POST', '/api/profile/2fa/email/setup', token: $token);

        // The account has a method already; an allowed check comes first, so the answer is not "already enabled".
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @param string $userType The prefix of the address that makes the test kernel resolve this user type.
     *
     * @return string The address of the new user.
     */
    private function register(string $userType): string
    {
        $email = sprintf('%s-%s@example.nl', $userType, uniqid());

        $this->json('POST', '/api/auth/register', body: [
            'email' => $email,
            'password' => self::PASSWORD,
            'firstName' => 'Methods',
            'lastName' => 'Test',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return $email;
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
