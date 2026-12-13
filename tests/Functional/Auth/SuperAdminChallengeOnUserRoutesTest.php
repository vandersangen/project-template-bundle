<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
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
        self::assertSame($superAdminUser, $loginService->completeWithCode($challenge, $code));
    }

    public function testSetupConfirmRefusesASuperAdminChallengeWithoutConfirmingTheMethod(): void
    {
        $superAdminUser = $this->createSuperAdminUser();
        $challenge = static::getContainer()->get(TwoFactorChallengeService::class)
            ->mint($superAdminUser, TwoFactorPurpose::SETUP);
        $start = static::getContainer()->get(TwoFactorLoginService::class)
            ->startSetupWithChallenge($challenge, TwoFactorMethodType::TOTP);

        $this->post('/api/auth/2fa/setup/confirm', [
            'challenge' => $challenge,
            'code' => TOTP::createFromSecret((string) $start->secret)->now(),
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertNull(
            static::getContainer()->get(TwoFactorSetupService::class)->findConfirmedSettingOf($superAdminUser),
        );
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
            if ($message instanceof Email && $message->getSubject() === 'Je inlogcode') {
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
