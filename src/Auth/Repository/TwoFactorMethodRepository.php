<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
