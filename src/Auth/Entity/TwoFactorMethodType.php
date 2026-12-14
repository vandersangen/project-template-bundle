<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Entity;

use Doctrine\ORM\Mapping as ORM;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodTypeRepository;

/**
 * A kind of two-factor method the bundle knows: `totp` (an authenticator app) or `email` (a code by mail).
 *
 * The rows come from the master data of the Auth module (bundle:master-data:load) and are matched on their cid, the
 * value of the enum Auth\Enum\TwoFactorMethodType. Migration Version20261211090000 inserts them as well, so a database
 * has them before master data is loaded.
 */
#[ORM\Entity(repositoryClass: TwoFactorMethodTypeRepository::class)]
#[ORM\Table(name: 'two_factor_method_types')]
#[ORM\UniqueConstraint(name: 'uniq_two_factor_method_types_cid', columns: ['cid'])]
class TwoFactorMethodType
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $cid = '';

    #[ORM\Column(length: 100)]
    private string $name = '';

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCid(): string
    {
        return $this->cid;
    }

    /**
     * @param string $cid The key of the type, a value of the enum Auth\Enum\TwoFactorMethodType.
     */
    public function setCid(string $cid): void
    {
        $this->cid = $cid;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * @param string $name The name of the type.
     */
    public function setName(string $name): void
    {
        $this->name = $name;
    }
}
