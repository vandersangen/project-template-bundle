<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorBackupCodeRepository;

/**
 * One backup code of a two-factor setting, stored only as a keyed hash.
 *
 * A backup code is used once: TwoFactorBackupCodeRepository marks it used in a single statement in the database, so
 * the usedAt of a loaded entity may be stale. The service never loads one to check a code.
 */
#[ORM\Entity(repositoryClass: TwoFactorBackupCodeRepository::class)]
#[ORM\Table(name: 'two_factor_backup_codes')]
#[ORM\UniqueConstraint(
    name: 'uniq_two_factor_backup_codes_setting_hash',
    columns: ['two_factor_user_setting_id', 'code_hash'],
)]
class TwoFactorBackupCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: TwoFactorUserSetting::class)]
    #[ORM\JoinColumn(name: 'two_factor_user_setting_id', nullable: false, onDelete: 'CASCADE')]
    private TwoFactorUserSetting $setting;

    #[ORM\Column(name: 'code_hash', length: 64)]
    private string $codeHash;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $usedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /**
     * @param TwoFactorUserSetting $setting   The setting the code belongs to.
     * @param string               $codeHash  The keyed hash of the code.
     * @param DateTimeImmutable    $createdAt When the code was made.
     */
    public function __construct(TwoFactorUserSetting $setting, string $codeHash, DateTimeImmutable $createdAt)
    {
        $this->setting = $setting;
        $this->codeHash = $codeHash;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSetting(): TwoFactorUserSetting
    {
        return $this->setting;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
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
