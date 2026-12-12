<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * The two-factor method of one account: at most one per user and one per super admin.
 *
 * A method is set up first and only counts once it is confirmed with a valid code; until then a login does not ask
 * for it. Exactly one of user and superAdminUser is set.
 */
#[ORM\Entity(repositoryClass: TwoFactorMethodRepository::class)]
#[ORM\Table(name: 'two_factor_methods')]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_methods_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_methods_super_admin_user', columns: ['super_admin_user_id'])]
class TwoFactorMethod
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

    #[ORM\Column(length: 20, enumType: TwoFactorMethodType::class)]
    private TwoFactorMethodType $method;

    /**
     * The TOTP secret, encrypted at rest (see TotpService). Null for a method by mail.
     */
    #[ORM\Column(name: 'totp_secret', length: 255, nullable: true)]
    private ?string $totpSecret = null;

    /**
     * One-time recovery codes, stored as password hashes. Each hash is removed as its code is used.
     *
     * @var list<string>|null
     */
    #[ORM\Column(name: 'backup_codes', type: Types::JSON, nullable: true)]
    private ?array $backupCodes = null;

    #[ORM\Column(name: 'confirmed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /**
     * @param TwoFactorSubject    $owner  The account the method belongs to.
     * @param TwoFactorMethodType $method The kind of method.
     *
     * @throws InvalidArgumentException When the owner is neither a User nor a SuperAdminUser.
     */
    public function __construct(TwoFactorSubject $owner, TwoFactorMethodType $method)
    {
        if ($owner instanceof User) {
            $this->user = $owner;
        } elseif ($owner instanceof SuperAdminUser) {
            $this->superAdminUser = $owner;
        } else {
            throw new InvalidArgumentException(sprintf('Unsupported two-factor owner %s.', $owner::class));
        }

        $this->method = $method;
        $this->createdAt = new DateTimeImmutable();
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

    public function getMethod(): TwoFactorMethodType
    {
        return $this->method;
    }

    public function getTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    /**
     * @param string|null $totpSecret The encrypted TOTP secret.
     */
    public function setTotpSecret(?string $totpSecret): void
    {
        $this->totpSecret = $totpSecret;
    }

    /**
     * @return list<string>|null
     */
    public function getBackupCodes(): ?array
    {
        return $this->backupCodes;
    }

    public function getConfirmedAt(): ?DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmedAt !== null;
    }

    /**
     * @param array<int, string> $backupCodeHashes The hashes of the backup codes handed out at confirmation.
     */
    public function confirm(array $backupCodeHashes): void
    {
        $this->backupCodes = array_values($backupCodeHashes);
        $this->confirmedAt = new DateTimeImmutable();
    }

    /**
     * @param array<int, string> $hashes The hashes of the backup codes still usable.
     */
    public function replaceBackupCodes(array $hashes): void
    {
        $this->backupCodes = array_values($hashes);
    }
}
