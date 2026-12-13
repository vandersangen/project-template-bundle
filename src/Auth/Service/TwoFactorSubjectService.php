<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * Finds the account behind an owner type and an id, as a challenge carries them, or an email address, as a super admin
 * types it to reset an account.
 */
readonly class TwoFactorSubjectService
{
    /**
     * @param UserService              $userService              Finds users.
     * @param SuperAdminUserRepository $superAdminUserRepository Finds super admins.
     */
    public function __construct(
        private UserService $userService,
        private SuperAdminUserRepository $superAdminUserRepository,
    ) {
    }

    /**
     * @param TwoFactorOwnerType $type Whether the account is a user or a super admin.
     * @param int                $id   The id of the account within its type.
     *
     * @return TwoFactorSubject|null The account, or null when it no longer exists.
     */
    public function findSubject(TwoFactorOwnerType $type, int $id): ?TwoFactorSubject
    {
        return match ($type) {
            TwoFactorOwnerType::USER => $this->userService->findById($id),
            TwoFactorOwnerType::SUPER_ADMIN => $this->superAdminUserRepository->find($id),
        };
    }

    /**
     * @param TwoFactorOwnerType $type  Whether the account is a user or a super admin.
     * @param string             $email The email address the account signs in with.
     *
     * @return TwoFactorSubject|null The account, or null when there is none with that address.
     */
    public function findSubjectByEmail(TwoFactorOwnerType $type, string $email): ?TwoFactorSubject
    {
        return match ($type) {
            TwoFactorOwnerType::USER => $this->userService->findByEmail($email),
            TwoFactorOwnerType::SUPER_ADMIN => $this->superAdminUserRepository->findByEmail($email),
        };
    }
}
