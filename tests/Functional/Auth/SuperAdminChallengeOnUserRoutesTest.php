<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\InvalidTwoFactorChallengeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorChallengeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorLoginService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;

/**
 * The bundle's /api/auth/2fa routes sign in users only. A super admin's challenge sent there is refused before
 * anything happens: no code is spent and no method is confirmed.
 */
class SuperAdminChallengeOnUserRoutesTest extends WebTestCase
{
    private KernelBrowser $client;

    /**
     * @var list<int>
     */
    private array $superAdminUserIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        $connection = static::getContainer()->get(EntityManagerInterface::class)->getConnection();

        foreach ($this->superAdminUserIds as $superAdminUserId) {
            $connection->executeStatement('DELETE FROM super_admin_users WHERE id = ?', [$superAdminUserId]);
        }

        parent::tearDown();
    }

    public function testVerifyRefusesASuperAdminChallengeWithoutSpendingTheCode(): void
    {
        $superAdminUser = $this->createSuperAdminUser();
        $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)
            ->getTypeByCid(TwoFactorMethodType::EMAIL);
        $setting = new TwoFactorUserSetting($superAdminUser, $methodType);
        $setting->confirm();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($setting);
        $entityManager->flush();
        $loginService = static::getContainer()->get(TwoFactorLoginService::class);
        $challenge = $loginService->startAfterPassword($superAdminUser)->challenge;
        self::assertIsString($challenge);
        $code = $this->codeFromLastMail();

        $this->post('/api/auth/2fa/verify', ['challenge' => $challenge, 'code' => $code]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertSame(
            $superAdminUser,
            $loginService->completeWithCode($challenge, $code, TwoFactorOwnerType::SUPER_ADMIN, null),
        );
    }

    public function testSetupConfirmRefusesASuperAdminChallengeWithoutConfirmingTheMethod(): void
    {
        $superAdminUser = $this->createSuperAdminUser();
        $challenge = static::getContainer()->get(TwoFactorChallengeService::class)
            ->mint($superAdminUser, TwoFactorPurpose::SETUP);
        $start = static::getContainer()->get(TwoFactorLoginService::class)
            ->startSetupWithChallenge($challenge, TwoFactorMethodType::TOTP, TwoFactorOwnerType::SUPER_ADMIN);

        $this->post('/api/auth/2fa/setup/confirm', [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret((string) $start->secret)->now(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertNull(
            static::getContainer()->get(TwoFactorSetupService::class)->findConfirmedSettingOf($superAdminUser),
        );
    }

    public function testAChallengeOfTheOtherOwnerTypeIsRefusedByTheService(): void
    {
        $superAdminUser = $this->createSuperAdminUser();
        $challenge = static::getContainer()->get(TwoFactorChallengeService::class)
            ->mint($superAdminUser, TwoFactorPurpose::SETUP);

        $this->expectException(InvalidTwoFactorChallengeException::class);

        static::getContainer()->get(TwoFactorLoginService::class)
            ->startSetupWithChallenge($challenge, TwoFactorMethodType::TOTP, TwoFactorOwnerType::USER);
    }

    /**
     * Leaving the owner type out used to accept both, so a project's own login that forgot it took a super admin's
     * challenge on the members' login.
     */
    public function testEveryMethodWithAChallengeRequiresTheOwnerType(): void
    {
        $methods = ['completeWithCode', 'resendCode', 'startSetupWithChallenge', 'confirmSetupWithChallenge'];

        foreach ($methods as $method) {
            $ownerType = array_find(
                (new ReflectionMethod(TwoFactorLoginService::class, $method))->getParameters(),
                self::isTheOwnerTypeParameter(...),
            );

            self::assertNotNull($ownerType, sprintf('%s() has no ownerType.', $method));
            self::assertFalse($ownerType->allowsNull(), sprintf('%s() accepts null as ownerType.', $method));
            self::assertFalse($ownerType->isOptional(), sprintf('%s() has a default ownerType.', $method));
        }
    }

    private static function isTheOwnerTypeParameter(ReflectionParameter $parameter): bool
    {
        return $parameter->getName() === 'ownerType';
    }

    private function createSuperAdminUser(): SuperAdminUser
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $superAdminUser = new SuperAdminUser();
        $superAdminUser->setEmail(sprintf('user-routes-%s@example.nl', uniqid()));
        $superAdminUser->setPassword('hash');
        $entityManager->persist($superAdminUser);
        $entityManager->flush();
        $this->superAdminUserIds[] = (int) $superAdminUser->getId();

        return $superAdminUser;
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
     * @param string               $path The path.
     * @param array<string, mixed> $body The JSON body.
     */
    private function post(string $path, array $body): void
    {
        $this->client->request(
            'POST',
            $path,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode($body),
        );
    }
}
