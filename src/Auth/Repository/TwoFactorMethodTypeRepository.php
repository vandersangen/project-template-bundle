<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType as TwoFactorMethodTypeCid;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorMethodTypeException;

/**
 * @extends ServiceEntityRepository<TwoFactorMethodType>
 */
class TwoFactorMethodTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorMethodType::class);
    }

    /**
     * @param TwoFactorMethodTypeCid $cid The cid of the type.
     *
     * @return TwoFactorMethodType The type with that cid.
     *
     * @throws UnknownTwoFactorMethodTypeException When the type is not in two_factor_method_types.
     */
    public function getTypeByCid(TwoFactorMethodTypeCid $cid): TwoFactorMethodType
    {
        $query = $this->createQueryBuilder('methodType')
            ->andWhere('methodType.cid = :cid');

        $query->setParameter('cid', $cid->value);

        /** @var TwoFactorMethodType|null $methodType */
        $methodType = $query->getQuery()->getOneOrNullResult();

        return $methodType ?? throw UnknownTwoFactorMethodTypeException::forCid($cid->value);
    }
}
