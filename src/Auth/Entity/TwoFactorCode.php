<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * A code sent by mail, stored only as a keyed hash.
 *
 * A code is usable until it expires, is used, or has had too many wrong attempts. Exactly one of user and
 * superAdminUser is set.
 */
#[ORM\Entity(repositoryClass: TwoFactorCodeRepository::class)]
#[ORM\Table(name: 'two_factor_codes')]
#[ORM\Index(name: 'idx_two_factor_codes_user_created', columns: ['user_id', 'created_at'])]
#[ORM\Index(name: 'idx_two_factor_codes_super_admin_user_created', columns: ['super_admin_user_id', 'created_at'])]
class TwoFactorCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: true, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: SuperAdminUser::class)]
    #[ORM\JoinColumn(name: 'super_admin_user_id', nullable: true, onDelete: 'CASCADE')]
    private ?SuperAdminUser $superAdminUser = null;

    #[ORM\Column(length: 20, enumType: TwoFactorPurpose::class)]
    private TwoFactorPurpose $purpose;

    #[ORM\Column(name: 'code_hash', length: 64)]
    private string $codeHash;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $usedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /**
     * @param TwoFactorSubject  $owner     The account the code is for.
     * @param TwoFactorPurpose  $purpose   What the code is for.
     * @param string            $codeHash  The keyed hash of the code.
     * @param DateTimeImmutable $createdAt When the code was made.
     * @param DateTimeImmutable $expiresAt When the code stops being valid.
     *
     * @throws InvalidArgumentException When the owner is neither a User nor a SuperAdminUser.
     */
    public function __construct(
        TwoFactorSubject $owner,
        TwoFactorPurpose $purpose,
        string $codeHash,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ) {
        if ($owner instanceof User) {
            $this->user = $owner;
        } elseif ($owner instanceof SuperAdminUser) {
            $this->superAdminUser = $owner;
        } else {
            throw new InvalidArgumentException(sprintf('Unsupported two-factor owner %s.', $owner::class));
        }

        $this->purpose = $purpose;
        $this->codeHash = $codeHash;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getSuperAdminUser(): ?SuperAdminUser
    {
        return $this->superAdminUser;
    }

    public function getPurpose(): TwoFactorPurpose
    {
        return $this->purpose;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getUsedAt(): ?DateTimeImmutable
    {
        return $this->usedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * @param DateTimeImmutable $now         The current time.
     * @param int               $maxAttempts How many wrong attempts a code allows.
     */
    public function isUsable(DateTimeImmutable $now, int $maxAttempts): bool
    {
        return $this->usedAt === null && $now < $this->expiresAt && $this->attempts < $maxAttempts;
    }

    public function recordFailedAttempt(): void
    {
        $this->attempts++;
    }

    /**
     * @param DateTimeImmutable $now The current time.
     */
    public function markUsed(DateTimeImmutable $now): void
    {
        $this->usedAt = $now;
    }
}
