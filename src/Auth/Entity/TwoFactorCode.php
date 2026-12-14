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
 * A code is usable until it expires, is used, or has had too many wrong attempts; TwoFactorCodeRepository claims an
 * attempt and marks a code used atomically in the database, so the attempts and usedAt of a loaded entity may be
 * stale. Exactly one of user and superAdminUser is set.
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

    #[ORM\Column(name: 'context_hash', length: 64, nullable: true)]
    private ?string $contextHash;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private int $attempts = 0;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $usedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /**
     * @param TwoFactorSubject  $owner       The account the code is for.
     * @param TwoFactorPurpose  $purpose     What the code is for.
     * @param string            $codeHash    The keyed hash of the code.
     * @param DateTimeImmutable $createdAt   When the code was made.
     * @param DateTimeImmutable $expiresAt   When the code stops being valid.
     * @param string|null       $contextHash The keyed hash of what the code is bound to (the action it confirms), or
     *                                       null when it is bound to nothing but its purpose.
     *
     * @throws InvalidArgumentException When the owner is neither a User nor a SuperAdminUser.
     */
    public function __construct(
        TwoFactorSubject $owner,
        TwoFactorPurpose $purpose,
        string $codeHash,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
        ?string $contextHash = null,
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
        $this->contextHash = $contextHash;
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

    public function getContextHash(): ?string
    {
        return $this->contextHash;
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
}
