<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUsedConfirmation;

/**
 * PERFORMANCE: a row lives only as long as its proof (minutes) and the expired ones go on every claim, through the
 * index on expires_at; the claim itself goes through the unique index on nonce. The table stays small however many
 * actions are confirmed.
 *
 * @extends ServiceEntityRepository<TwoFactorUsedConfirmation>
 */
class TwoFactorUsedConfirmationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TwoFactorUsedConfirmation::class);
    }

    /**
     * Stores the nonce in a single statement, so of parallel requests with the same proof only one succeeds. No entity
     * is loaded or persisted, so nothing is left for a later flush.
     *
     * @param string            $nonce     The nonce of the proof.
     * @param DateTimeImmutable $expiresAt When the proof expires.
     *
     * @return bool Whether this call claimed the nonce; false when it was claimed before.
     */
    public function claimNonceOnce(string $nonce, DateTimeImmutable $expiresAt): bool
    {
        try {
            $this->getEntityManager()->getConnection()->executeStatement(
                'INSERT INTO two_factor_used_confirmations (nonce, expires_at) VALUES (:nonce, :expiresAt)',
                ['nonce' => $nonce, 'expiresAt' => $expiresAt],
                ['nonce' => Types::STRING, 'expiresAt' => Types::DATETIME_IMMUTABLE],
            );
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * @param DateTimeImmutable $now The current time; a nonce whose proof expired before it is no longer needed.
     */
    public function removeExpiredBefore(DateTimeImmutable $now): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM two_factor_used_confirmations WHERE expires_at < :now',
            ['now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
