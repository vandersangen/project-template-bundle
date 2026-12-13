<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorChallengeService;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * A user type whose mode is off (the test kernel's `outsider`, an address starting with `off-`) has no two-factor at
 * all: it cannot set up a method, so no user believes to be protected while not, and a login completes on the
 * password alone, even when a method is still stored from before the mode was switched off.
 */
class TwoFactorModeOffFlowTest extends WebTestCase
{
    private const string PASSWORD = 'SecurePassword123!';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testProfileTotpSetupIsForbidden(): void
    {
        $token = $this->register();

        $this->json('POST', '/api/profile/2fa/setup', token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testProfileEmailSetupIsForbiddenAndMailsNoCode(): void
    {
        $token = $this->register();

        $this->json('POST', '/api/profile/2fa/email/setup', token: $token);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertEmailCount(0);
    }

    public function testSetupWithAChallengeIsForbidden(): void
    {
        $this->client->disableReboot();
        $user = $this->createUser(withConfirmedMethod: false);
        $challengeService = static::getContainer()->get(TwoFactorChallengeService::class);
        $challenge = $challengeService->mint($user, TwoFactorPurpose::SETUP);

        $this->json('POST', '/api/auth/2fa/setup', body: ['challenge' => $challenge, 'method' => 'totp']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * Deliberate: off means two-factor does not exist for the user type, so a method stored before the mode was
     * switched off is not asked for.
     */
    public function testLoginWithAStoredMethodCompletesOnThePassword(): void
    {
        $this->client->disableReboot();
        $user = $this->createUser(withConfirmedMethod: true);

        $login = $this->json('POST', '/api/auth/login', body: [
            'email' => $user->getEmail(),
            'password' => self::PASSWORD,
        ]);

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('token', $login);
        self::assertArrayNotHasKey('twoFactorRequired', $login);
    }

    private function register(): string
    {
        $data = $this->json('POST', '/api/auth/register', body: [
            'email' => sprintf('off-%s@example.nl', uniqid()),
            'password' => self::PASSWORD,
            'firstName' => 'Off',
            'lastName' => 'Outsider',
        ]);

        return $data['token'];
    }

    private function createUser(bool $withConfirmedMethod): User
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $user = new User();
        $user->setEmail(sprintf('off-%s@example.nl', uniqid()));
        $user->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT));
        $user->setFirstName('Off');
        $user->setLastName('Outsider');
        $entityManager->persist($user);

        if ($withConfirmedMethod) {
            $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)
                ->getTypeByCid(TwoFactorMethodType::EMAIL);
            $setting = new TwoFactorUserSetting($user, $methodType);
            $setting->confirm();
            $entityManager->persist($setting);
        }

        $entityManager->flush();

        return $user;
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
