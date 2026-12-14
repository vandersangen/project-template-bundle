<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository;

use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SuperAdminUser>
 */
class SuperAdminUserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SuperAdminUser::class);
    }

    /**
     * @param string $email The email address, the login identifier.
     *
     * @return SuperAdminUser|null The super admin with that address, or null when there is none.
     */
    public function findByEmail(string $email): ?SuperAdminUser
    {
        return $this->findOneBy(['email' => $email]);
    }
}
