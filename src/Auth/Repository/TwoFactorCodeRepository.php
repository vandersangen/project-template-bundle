<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * PERFORMANCE: every query is for one owner and goes through the index on (owner, created_at); codes older than a
 * day are removed as new ones are sent, so an owner has only a handful of rows.
 *
 * @extends ServiceEntityRepository<TwoFactorCode>
 */
class TwoFactorCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorCode::class);
    }

    /**
     * @param TwoFactorSubject $subject The account.
     * @param TwoFactorPurpose $purpose What the code is for.
     *
     * @return TwoFactorCode|null The newest code of the account for that purpose, or null when there is none.
     */
    public function findLatestCodeOf(TwoFactorSubject $subject, TwoFactorPurpose $purpose): ?TwoFactorCode
    {
        $query = $this->createQueryBuilder('code')
            ->andWhere($this->ownerCondition($subject))
            ->andWhere('code.purpose = :purpose')
            ->orderBy('code.createdAt', 'DESC')
            ->addOrderBy('code.id', 'DESC')
            ->setMaxResults(1);

        $query->setParameter('ownerId', $subject->getId());
        $query->setParameter('purpose', $purpose);

        /** @var TwoFactorCode|null $code */
        $code = $query->getQuery()->getOneOrNullResult();

        return $code;
    }

    /**
     * @param TwoFactorSubject  $subject The account.
     * @param DateTimeImmutable $since   The start of the window.
     *
     * @return int How many codes, of any purpose, the account got from the start of the window.
     */
    public function countCodesOfSince(TwoFactorSubject $subject, DateTimeImmutable $since): int
    {
        $query = $this->createQueryBuilder('code')
            ->select('COUNT(1)')
            ->andWhere($this->ownerCondition($subject))
            ->andWhere('code.createdAt >= :since');

        $query->setParameter('ownerId', $subject->getId());
        $query->setParameter('since', $since, Types::DATETIME_IMMUTABLE);

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /**
     * @param TwoFactorSubject  $subject The account.
     * @param DateTimeImmutable $before  Codes made before this moment are removed.
     */
    public function removeCodesOfOlderThan(TwoFactorSubject $subject, DateTimeImmutable $before): void
    {
        $query = $this->createQueryBuilder('code')
            ->delete()
            ->andWhere($this->ownerCondition($subject))
            ->andWhere('code.createdAt < :before');

        $query->setParameter('ownerId', $subject->getId());
        $query->setParameter('before', $before, Types::DATETIME_IMMUTABLE);

        $query->getQuery()->execute();
    }

    /**
     * @param TwoFactorSubject $subject The account whose codes are removed.
     */
    public function removeAllCodesOf(TwoFactorSubject $subject): void
    {
        $query = $this->createQueryBuilder('code')
            ->delete()
            ->andWhere($this->ownerCondition($subject));

        $query->setParameter('ownerId', $subject->getId());

        $query->getQuery()->execute();
    }

    /**
     * @param TwoFactorCode $code The code to store.
     */
    public function save(TwoFactorCode $code): void
    {
        $this->getEntityManager()->persist($code);
        $this->getEntityManager()->flush();
    }

    /**
     * @param TwoFactorSubject $subject The account.
     *
     * @return string The condition on the owner column of the account, with the parameter :ownerId.
     */
    private function ownerCondition(TwoFactorSubject $subject): string
    {
        if ($subject->getTwoFactorOwnerType() === TwoFactorOwnerType::USER) {
            return 'IDENTITY(code.user) = :ownerId';
        }

        return 'IDENTITY(code.superAdminUser) = :ownerId';
    }
}
