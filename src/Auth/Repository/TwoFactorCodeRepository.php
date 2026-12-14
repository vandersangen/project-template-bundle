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
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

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
     * Locks the row of the account until the open transaction ends, so parallel sends of a code to the same account
     * read the limits and store their code one after the other. Call it inside a transaction.
     *
     * @param TwoFactorSubject $subject The account.
     */
    public function lockOwnerOf(TwoFactorSubject $subject): void
    {
        $ownerClass = $subject->getTwoFactorOwnerType() === TwoFactorOwnerType::USER
            ? User::class
            : SuperAdminUser::class;
        $ownerTable = $this->getEntityManager()->getClassMetadata($ownerClass)->getTableName();

        $this->getEntityManager()->getConnection()->executeQuery(
            sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $ownerTable),
            ['id' => $subject->getId()],
            ['id' => Types::INTEGER],
        );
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
     * @param DateTimeImmutable $since   The start of the window.
     *
     * @return TwoFactorCode|null The oldest code, of any purpose, the account got from the start of the window.
     */
    public function findOldestCodeOfSince(TwoFactorSubject $subject, DateTimeImmutable $since): ?TwoFactorCode
    {
        $query = $this->createQueryBuilder('code')
            ->andWhere($this->ownerCondition($subject))
            ->andWhere('code.createdAt >= :since')
            ->orderBy('code.createdAt', 'ASC')
            ->addOrderBy('code.id', 'ASC')
            ->setMaxResults(1);

        $query->setParameter('ownerId', $subject->getId());
        $query->setParameter('since', $since, Types::DATETIME_IMMUTABLE);

        /** @var TwoFactorCode|null $code */
        $code = $query->getQuery()->getOneOrNullResult();

        return $code;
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
     * Counts one attempt on the code in a single statement, so parallel requests cannot read the same count: only an
     * attempt that the database lets through may compare the code.
     *
     * @param TwoFactorCode     $code        The code to try.
     * @param int               $maxAttempts How many attempts a code allows.
     * @param DateTimeImmutable $now         The current time.
     *
     * @return bool Whether the attempt was claimed: the code was unused, unexpired and had attempts left.
     */
    public function claimAttemptOn(TwoFactorCode $code, int $maxAttempts, DateTimeImmutable $now): bool
    {
        $claimedRows = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE two_factor_codes SET attempts = attempts + 1
             WHERE id = :id AND used_at IS NULL AND attempts < :maxAttempts AND expires_at > :now',
            ['id' => $code->getId(), 'maxAttempts' => $maxAttempts, 'now' => $now],
            ['id' => Types::INTEGER, 'maxAttempts' => Types::INTEGER, 'now' => Types::DATETIME_IMMUTABLE],
        );

        return $claimedRows === 1;
    }

    /**
     * Asks the database, not the entity in memory, whose attempts and use are changed by single statements.
     *
     * @param TwoFactorCode     $code        The code.
     * @param int               $maxAttempts How many attempts a code allows.
     * @param DateTimeImmutable $now         The current time.
     *
     * @return bool Whether the code can still be used: unused, unexpired and with attempts left.
     */
    public function isUsable(TwoFactorCode $code, int $maxAttempts, DateTimeImmutable $now): bool
    {
        $usableRows = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(1) FROM two_factor_codes
             WHERE id = :id AND used_at IS NULL AND attempts < :maxAttempts AND expires_at > :now',
            ['id' => $code->getId(), 'maxAttempts' => $maxAttempts, 'now' => $now],
            ['id' => Types::INTEGER, 'maxAttempts' => Types::INTEGER, 'now' => Types::DATETIME_IMMUTABLE],
        );

        return (int) $usableRows === 1;
    }

    /**
     * Marks the code used in a single statement, so only one of parallel requests with the right code succeeds.
     *
     * @param TwoFactorCode     $code The code that was typed correctly.
     * @param DateTimeImmutable $now  The current time.
     *
     * @return bool Whether this call used the code; false when it was used already.
     */
    public function markUsedOnce(TwoFactorCode $code, DateTimeImmutable $now): bool
    {
        $usedRows = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE two_factor_codes SET used_at = :now WHERE id = :id AND used_at IS NULL',
            ['id' => $code->getId(), 'now' => $now],
            ['id' => Types::INTEGER, 'now' => Types::DATETIME_IMMUTABLE],
        );

        return $usedRows === 1;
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
