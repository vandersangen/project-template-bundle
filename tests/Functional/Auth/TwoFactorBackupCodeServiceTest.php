<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorBackupCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUserSettingRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorBackupCodeService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class TwoFactorBackupCodeServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private CredentialEncryptor $credentialEncryptor;
    private MockClock $clock;
    private TwoFactorBackupCodeService $service;

    /**
     * @var list<int>
     */
    private array $userIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->credentialEncryptor = new CredentialEncryptor('two-factor-backup-code-test-secret');
        $this->clock = new MockClock('2026-12-13 10:00:00');
        $this->service = new TwoFactorBackupCodeService(
            $container->get(TwoFactorBackupCodeRepository::class),
            $this->credentialEncryptor,
            $this->clock,
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }

        parent::tearDown();
    }

    public function testEightCodesAreStoredOnlyAsKeyedHashes(): void
    {
        $setting = $this->createSetting();

        $plainCodes = $this->service->replaceBackupCodesOf($setting);

        $this->assertCount(8, $plainCodes);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{5}-[0-9a-f]{5}$/', $plainCodes[0]);

        $storedHashes = $this->storedHashesOf($setting);
        $expectedHash = $this->credentialEncryptor->keyedHash(
            str_replace('-', '', $plainCodes[0]),
            'two_factor_backup_code',
        );

        $this->assertCount(8, $storedHashes);
        $this->assertContains($expectedHash, $storedHashes);
        $this->assertNotContains($plainCodes[0], $storedHashes);
    }

    public function testACodeIsUsedOnceIgnoringCaseSpacesAndDashes(): void
    {
        $setting = $this->createSetting();
        $plainCodes = $this->service->replaceBackupCodesOf($setting);
        $typedCode = sprintf(' %s ', strtoupper(str_replace('-', ' - ', $plainCodes[3])));

        $this->assertTrue($this->service->useBackupCode($setting, $typedCode));
        $this->assertFalse($this->service->useBackupCode($setting, $plainCodes[3]));

        $usedAt = $this->connection->fetchFirstColumn(
            'SELECT used_at FROM two_factor_backup_codes
            WHERE two_factor_user_setting_id = ? AND used_at IS NOT NULL',
            [$setting->getId()],
        );

        $this->assertSame(['2026-12-13 10:00:00'], $usedAt);
    }

    public function testAnUnknownOrEmptyCodeIsRefused(): void
    {
        $setting = $this->createSetting();
        $this->service->replaceBackupCodesOf($setting);

        $this->assertFalse($this->service->useBackupCode($setting, 'zzzzz-zzzzz'));
        $this->assertFalse($this->service->useBackupCode($setting, ' - '));
    }

    public function testACodeOfAnotherSettingIsRefused(): void
    {
        $setting = $this->createSetting();
        $otherSetting = $this->createSetting();
        $otherCodes = $this->service->replaceBackupCodesOf($otherSetting);
        $this->service->replaceBackupCodesOf($setting);

        $this->assertFalse($this->service->useBackupCode($setting, $otherCodes[0]));
    }

    public function testNewCodesReplaceEveryOldCode(): void
    {
        $setting = $this->createSetting();
        $oldCodes = $this->service->replaceBackupCodesOf($setting);
        $this->service->useBackupCode($setting, $oldCodes[0]);

        $newCodes = $this->service->replaceBackupCodesOf($setting);

        $this->assertCount(8, $this->storedHashesOf($setting));
        $this->assertFalse($this->service->useBackupCode($setting, $oldCodes[1]));
        $this->assertTrue($this->service->useBackupCode($setting, $newCodes[0]));
    }

    public function testCodesGoWithTheirSetting(): void
    {
        $setting = $this->createSetting();
        $this->service->replaceBackupCodesOf($setting);
        $settingId = $setting->getId();

        static::getContainer()->get(TwoFactorUserSettingRepository::class)->remove($setting);

        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ?',
            [$settingId],
        ));
    }

    /**
     * @param TwoFactorUserSetting $setting The setting.
     *
     * @return list<string> The stored hashes of its backup codes.
     */
    private function storedHashesOf(TwoFactorUserSetting $setting): array
    {
        /** @var list<string> $hashes */
        $hashes = $this->connection->fetchFirstColumn(
            'SELECT code_hash FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ?',
            [$setting->getId()],
        );

        return $hashes;
    }

    private function createSetting(): TwoFactorUserSetting
    {
        $user = new User();
        $user->setEmail(sprintf('two-factor-backup-%s@example.com', uniqid('', true)));
        $user->setPassword('hash');
        $user->setFirstName('Two');
        $user->setLastName('Factor');
        $this->entityManager->persist($user);

        $methodType = static::getContainer()->get(TwoFactorMethodTypeRepository::class)
            ->getTypeByCid(TwoFactorMethodType::TOTP);
        $setting = new TwoFactorUserSetting($user, $methodType);
        $setting->confirm();
        $this->entityManager->persist($setting);
        $this->entityManager->flush();
        $this->userIds[] = (int) $user->getId();

        return $setting;
    }
}
