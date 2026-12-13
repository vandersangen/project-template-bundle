<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUsedConfirmationRepository;

/**
 * The nonce of a proof of a confirmed action that was accepted, so the proof is accepted only once.
 *
 * A row is written and removed only by TwoFactorUsedConfirmationRepository, in single statements; it holds no personal
 * data and lives as long as the proof could still be valid.
 */
#[ORM\Entity(repositoryClass: TwoFactorUsedConfirmationRepository::class)]
#[ORM\Table(name: 'two_factor_used_confirmations')]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_used_confirmations_nonce', columns: ['nonce'])]
#[ORM\Index(name: 'idx_two_factor_used_confirmations_expires', columns: ['expires_at'])]
class TwoFactorUsedConfirmation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $nonce;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiresAt;

    /**
     * @param string            $nonce     The nonce of the accepted proof.
     * @param DateTimeImmutable $expiresAt When the proof would have expired; the row may go after it.
     */
    public function __construct(string $nonce, DateTimeImmutable $expiresAt)
    {
        $this->nonce = $nonce;
        $this->expiresAt = $expiresAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNonce(): string
    {
        return $this->nonce;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
