<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * @extends ServiceEntityRepository<TwoFactorUserSetting>
 */
class TwoFactorUserSettingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorUserSetting::class);
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return TwoFactorUserSetting|null The setting of the account, confirmed or not, or null when it has none.
     */
    public function findSettingOf(TwoFactorSubject $subject): ?TwoFactorUserSetting
    {
        $ownerField = $subject->getTwoFactorOwnerType() === TwoFactorOwnerType::USER ? 'user' : 'superAdminUser';

        $query = $this->createQueryBuilder('setting')
            ->addSelect('methodType')
            ->innerJoin('setting.methodType', 'methodType')
            ->andWhere(sprintf('IDENTITY(setting.%s) = :ownerId', $ownerField));

        $query->setParameter('ownerId', $subject->getId());

        /** @var TwoFactorUserSetting|null $setting */
        $setting = $query->getQuery()->getOneOrNullResult();

        return $setting;
    }

    /**
     * Claims the time step of an accepted TOTP code in a single statement: only a step later than the last one claimed
     * succeeds, so of parallel requests with the same code only one does. The entity is not touched, so nothing is left
     * in the unit of work that a later flush could write back.
     *
     * @param TwoFactorUserSetting $setting  The setting.
     * @param int                  $timeStep The time step of the code.
     *
     * @return bool Whether this call claimed the step; false when it or a later one was claimed already.
     */
    public function claimTotpTimeStepOnce(TwoFactorUserSetting $setting, int $timeStep): bool
    {
        $claimedRows = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE two_factor_user_settings SET last_totp_step = :timeStep
                WHERE id = :id AND (last_totp_step IS NULL OR last_totp_step < :timeStep)',
            ['id' => $setting->getId(), 'timeStep' => $timeStep],
            ['id' => Types::INTEGER, 'timeStep' => Types::INTEGER],
        );

        return $claimedRows === 1;
    }

    /**
     * @param TwoFactorUserSetting $setting The setting to store.
     */
    public function save(TwoFactorUserSetting $setting): void
    {
        $this->getEntityManager()->persist($setting);
        $this->getEntityManager()->flush();
    }

    /**
     * Removes the setting; its backup codes go with it (ON DELETE CASCADE).
     *
     * @param TwoFactorUserSetting $setting The setting to delete.
     */
    public function remove(TwoFactorUserSetting $setting): void
    {
        $this->getEntityManager()->remove($setting);
        $this->getEntityManager()->flush();
    }
}
