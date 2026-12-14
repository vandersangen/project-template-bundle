<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\Tests\App\Security\TestApiUserAuthenticator;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * POST /api/super-admin/two-factor/reset: a super admin switches off the two-factor of an account that lost its second
 * factor, but never its own.
 */
class SuperAdminTwoFactorResetControllerTest extends WebTestCase
{
    private const string PATH = '/api/super-admin/two-factor/reset';

    private KernelBrowser $client;
    private SuperAdminUser $superAdmin;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->superAdmin = $this->createSuperAdmin();
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement("DELETE FROM users WHERE email LIKE 'reset-2fa-%'");
        $this->connection()->executeStatement("DELETE FROM super_admin_users WHERE email LIKE 'reset-2fa-%'");

        parent::tearDown();
    }

    public function testResetsTheTwoFactorOfAUser(): void
    {
        $user = $this->createUser();
        $this->confirmTotpFor($user);

        $this->request(['ownerType' => 'user', 'identifier' => $user->getEmail()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->countSettingsOf('user_id', (int) $user->getId()));
    }

    public function testResetsTheTwoFactorOfAnotherSuperAdmin(): void
    {
        $otherSuperAdmin = $this->createSuperAdmin();
        $this->confirmTotpFor($otherSuperAdmin);

        $this->request(['ownerType' => 'super_admin', 'identifier' => $otherSuperAdmin->getEmail()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->countSettingsOf('super_admin_user_id', (int) $otherSuperAdmin->getId()));
    }

    public function testASuperAdminCannotResetItsOwnTwoFactor(): void
    {
        $this->confirmTotpFor($this->superAdmin);

        $this->request(['ownerType' => 'super_admin', 'identifier' => $this->superAdmin->getEmail()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(
            ['error' => 'A super admin cannot reset their own two-factor authentication here'],
            $this->responseData(),
        );
        $this->assertSame(1, $this->countSettingsOf('super_admin_user_id', (int) $this->superAdmin->getId()));
    }

    public function testAnUnknownAccountIsNotFound(): void
    {
        $this->request(['ownerType' => 'user', 'identifier' => 'reset-2fa-nobody@example.com']);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame(['error' => 'No account found'], $this->responseData());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'nothing' => [[]];
        yield 'unknown owner type' => [['ownerType' => 'admin', 'identifier' => 'a@example.com']];
        yield 'no identifier' => [['ownerType' => 'user']];
        yield 'empty identifier' => [['ownerType' => 'user', 'identifier' => '']];
        yield 'identifier no string' => [['ownerType' => 'user', 'identifier' => 12]];
    }

    /**
     * @param array<string, mixed> $body The body.
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsABadRequest(array $body): void
    {
        $this->request($body);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame(
            ['error' => 'ownerType (user or super_admin) and identifier are required'],
            $this->responseData(),
        );
    }

    public function testAPlainUserIsRefused(): void
    {
        $user = $this->createUser();
        $this->confirmTotpFor($user);

        $this->request(['ownerType' => 'user', 'identifier' => $user->getEmail()], (string) $user->getEmail());

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(1, $this->countSettingsOf('user_id', (int) $user->getId()));
    }

    public function testACallerWhoIsNotSignedInIsRefused(): void
    {
        $this->client->request('POST', self::PATH, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testTheResetCommandIsGone(): void
    {
        $application = new Application(static::$kernel);

        $this->assertFalse($application->has('bundle:two-factor:reset'));
    }

    /**
     * @param array<string, mixed> $body The JSON body.
     * @param string|null          $user The user to sign in as; the super admin when null.
     */
    private function request(array $body, ?string $user = null): void
    {
        $this->client->request(
            'POST',
            self::PATH,
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_' . str_replace('-', '_', strtoupper(TestApiUserAuthenticator::HEADER))
                    => $user ?? $this->superAdmin->getEmail(),
            ],
            (string) json_encode($body),
        );
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(sprintf('reset-2fa-%s@example.com', uniqid()));
        $user->setPassword('not-used');
        $user->setFirstName('Reset');
        $user->setLastName('User');
        $this->entityManager()->persist($user);
        $this->entityManager()->flush();

        return $user;
    }

    private function createSuperAdmin(): SuperAdminUser
    {
        $superAdmin = new SuperAdminUser();
        $superAdmin->setEmail(sprintf('reset-2fa-admin-%s@example.com', uniqid()));
        $superAdmin->setPassword('not-used');
        $this->entityManager()->persist($superAdmin);
        $this->entityManager()->flush();

        return $superAdmin;
    }

    private function confirmTotpFor(TwoFactorSubject $subject): void
    {
        $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)
            ->getTypeByCid(TwoFactorMethodType::TOTP);
        $setting = new TwoFactorUserSetting($subject, $methodType);
        $setting->setTotpSecret('not-used');
        $setting->confirm();
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();
    }

    private function countSettingsOf(string $ownerColumn, int $ownerId): int
    {
        return (int) $this->connection()->fetchOne(
            sprintf('SELECT COUNT(1) FROM two_factor_user_settings WHERE %s = ?', $ownerColumn),
            [$ownerId],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function responseData(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($data);

        return $data;
    }

    private function entityManager(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }
}
