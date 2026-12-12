<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity;

use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: SuperAdminUserRepository::class)]
#[ORM\Table(name: 'super_admin_users')]
class SuperAdminUser implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorSubject
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    private ?string $username = null;

    #[ORM\Column(length: 255)]
    private ?string $password = null;

    /**
     * The address a two-factor code by mail goes to. Optional: without it the super admin can only use TOTP.
     */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $email = null;

    #[ORM\Column]
    private ?DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;
        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;
        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;
        return $this;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }

    public function getTwoFactorOwnerType(): TwoFactorOwnerType
    {
        return TwoFactorOwnerType::SUPER_ADMIN;
    }

    public function getTwoFactorEmail(): ?string
    {
        return $this->email;
    }

    public function getTwoFactorAccountName(): string
    {
        return (string) $this->username;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->username;
    }

    public function getRoles(): array
    {
        return ['ROLE_SUPER_ADMIN'];
    }

    public function eraseCredentials(): void
    {
    }
}
