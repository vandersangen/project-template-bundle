<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType as TwoFactorMethodTypeCid;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUserSettingRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

/**
 * The two-factor setting of one account: which method it uses, at most one per user and one per super admin.
 *
 * A setting is set up first and only counts once it is confirmed with a valid code; until then a login does not ask
 * for it. Its backup codes are rows of TwoFactorBackupCode. Exactly one of user and superAdminUser is set.
 */
#[ORM\Entity(repositoryClass: TwoFactorUserSettingRepository::class)]
#[ORM\Table(name: 'two_factor_user_settings')]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_user_settings_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_user_settings_super_admin_user', columns: ['super_admin_user_id'])]
#[ORM\Index(name: 'idx_two_factor_user_settings_method_type', columns: ['method_type_id'])]
class TwoFactorUserSetting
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

    #[ORM\ManyToOne(targetEntity: TwoFactorMethodType::class)]
    #[ORM\JoinColumn(name: 'method_type_id', nullable: false)]
    private TwoFactorMethodType $methodType;

    /**
     * The TOTP secret, encrypted at rest (see TotpService). Null for the method by mail.
     */
    #[ORM\Column(name: 'totp_secret', length: 255, nullable: true)]
    private ?string $totpSecret = null;

    /**
     * The time step of the last TOTP code accepted, so it and the codes before it are not accepted again. Written only
     * by TwoFactorUserSettingRepository::claimTotpTimeStepOnce() in one conditional UPDATE, never through the entity:
     * the value in memory may be older than the stored one and is never read, and it is never changed, so a flush does
     * not write it back.
     */
    #[ORM\Column(name: 'last_totp_step', nullable: true)]
    private ?int $lastTotpStep = null;

    #[ORM\Column(name: 'confirmed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $confirmedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /**
     * @param TwoFactorSubject    $owner      The account the setting belongs to.
     * @param TwoFactorMethodType $methodType The kind of method, from TwoFactorMethodTypeRepository::getTypeByCid().
     *
     * @throws InvalidArgumentException When the owner is neither a User nor a SuperAdminUser.
     */
    public function __construct(TwoFactorSubject $owner, TwoFactorMethodType $methodType)
    {
        if ($owner instanceof User) {
            $this->user = $owner;
        } elseif ($owner instanceof SuperAdminUser) {
            $this->superAdminUser = $owner;
        } else {
            throw new InvalidArgumentException(sprintf('Unsupported two-factor owner %s.', $owner::class));
        }

        $this->methodType = $methodType;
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

    public function getMethodType(): TwoFactorMethodType
    {
        return $this->methodType;
    }

    /**
     * @return TwoFactorMethodTypeCid The method, as the enum of its cid.
     */
    public function getMethod(): TwoFactorMethodTypeCid
    {
        return TwoFactorMethodTypeCid::from($this->methodType->getCid());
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

    public function confirm(): void
    {
        $this->confirmedAt = new DateTimeImmutable();
    }
}
