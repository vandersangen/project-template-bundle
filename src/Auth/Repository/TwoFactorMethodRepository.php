<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethod;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * @extends ServiceEntityRepository<TwoFactorMethod>
 */
class TwoFactorMethodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorMethod::class);
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return TwoFactorMethod|null The method of the account, confirmed or not, or null when it has none.
     */
    public function findMethodOf(TwoFactorSubject $subject): ?TwoFactorMethod
    {
        $ownerField = $subject->getTwoFactorOwnerType() === TwoFactorOwnerType::USER ? 'user' : 'superAdminUser';

        $query = $this->createQueryBuilder('method')
            ->andWhere(sprintf('IDENTITY(method.%s) = :ownerId', $ownerField));

        $query->setParameter('ownerId', $subject->getId());

        /** @var TwoFactorMethod|null $method */
        $method = $query->getQuery()->getOneOrNullResult();

        return $method;
    }

    /**
     * Replaces the backup codes in a single statement, only while they are still the ones the caller read, so of
     * parallel requests with the same backup code only one uses it.
     *
     * @param TwoFactorMethod    $method               The confirmed method.
     * @param array<int, string> $expectedBackupCodes  The hashes as read before the code was checked.
     * @param array<int, string> $remainingBackupCodes The hashes without the code that was used.
     *
     * @return bool Whether this call replaced them; false when another request changed them first.
     */
    public function replaceBackupCodesOnce(
        TwoFactorMethod $method,
        array $expectedBackupCodes,
        array $remainingBackupCodes,
    ): bool {
        $replacedRows = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE two_factor_methods SET backup_codes = :remaining
             WHERE id = :id AND backup_codes = CAST(:expected AS JSON)',
            [
                'id' => $method->getId(),
                'expected' => json_encode(array_values($expectedBackupCodes), JSON_THROW_ON_ERROR),
                'remaining' => array_values($remainingBackupCodes),
            ],
            ['id' => Types::INTEGER, 'expected' => Types::STRING, 'remaining' => Types::JSON],
        );

        return $replacedRows === 1;
    }

    /**
     * @param TwoFactorMethod $method The method to store.
     */
    public function save(TwoFactorMethod $method): void
    {
        $this->getEntityManager()->persist($method);
        $this->getEntityManager()->flush();
    }

    /**
     * @param TwoFactorMethod $method The method to delete.
     */
    public function remove(TwoFactorMethod $method): void
    {
        $this->getEntityManager()->remove($method);
        $this->getEntityManager()->flush();
    }
}
