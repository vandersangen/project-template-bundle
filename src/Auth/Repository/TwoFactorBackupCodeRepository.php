<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorBackupCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;

/**
 * PERFORMANCE: every query is for one setting and goes through the unique index on (setting, code_hash); a setting
 * has eight rows, replaced as a whole when new codes are made.
 *
 * @extends ServiceEntityRepository<TwoFactorBackupCode>
 */
class TwoFactorBackupCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorBackupCode::class);
    }

    /**
     * Looks the code up by its hash without loading an entity, so nothing is left in the unit of work that a later
     * flush could write back.
     *
     * @param TwoFactorUserSetting $setting  The setting.
     * @param string               $codeHash The keyed hash of the typed code.
     *
     * @return int|null The id of the backup code with that hash, used or not, or null when the setting has none.
     */
    public function findBackupCodeIdByHash(TwoFactorUserSetting $setting, string $codeHash): ?int
    {
        $query = $this->createQueryBuilder('backupCode')
            ->select('backupCode.id')
            ->andWhere('IDENTITY(backupCode.setting) = :settingId')
            ->andWhere('backupCode.codeHash = :codeHash');

        $query->setParameter('settingId', $setting->getId());
        $query->setParameter('codeHash', $codeHash);

        $backupCodeId = $query->getQuery()->getOneOrNullResult();

        return $backupCodeId === null ? null : (int) $backupCodeId['id'];
    }

    /**
     * Marks the backup code used in a single statement, so of parallel requests with the same code only one succeeds.
     *
     * @param int               $backupCodeId The id of the backup code.
     * @param DateTimeImmutable $now          The current time.
     *
     * @return bool Whether this call used the code; false when it was used already.
     */
    public function markUsedOnce(int $backupCodeId, DateTimeImmutable $now): bool
    {
        $usedRows = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE two_factor_backup_codes SET used_at = :now WHERE id = :id AND used_at IS NULL',
            ['id' => $backupCodeId, 'now' => $now],
            ['id' => Types::INTEGER, 'now' => Types::DATETIME_IMMUTABLE],
        );

        return $usedRows === 1;
    }

    /**
     * @param TwoFactorUserSetting $setting The setting whose backup codes are removed, used or not.
     */
    public function removeAllBackupCodesOf(TwoFactorUserSetting $setting): void
    {
        $query = $this->createQueryBuilder('backupCode')
            ->delete()
            ->andWhere('IDENTITY(backupCode.setting) = :settingId');

        $query->setParameter('settingId', $setting->getId());

        $query->getQuery()->execute();
    }

    /**
     * @param array<int, TwoFactorBackupCode> $backupCodes The backup codes to store.
     */
    public function saveAll(array $backupCodes): void
    {
        foreach ($backupCodes as $backupCode) {
            $this->getEntityManager()->persist($backupCode);
        }

        $this->getEntityManager()->flush();
    }
}
