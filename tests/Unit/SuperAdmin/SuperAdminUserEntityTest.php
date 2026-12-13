<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\SuperAdmin;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;

class SuperAdminUserEntityTest extends TestCase
{
    private SuperAdminUser $user;

    protected function setUp(): void
    {
        $this->user = new SuperAdminUser();
    }

    public function testNewUserHasNullId(): void
    {
        $this->assertNull($this->user->getId());
    }

    public function testNewUserHasCreatedAt(): void
    {
        $this->assertInstanceOf(DateTimeImmutable::class, $this->user->getCreatedAt());
    }

    public function testSetAndGetEmail(): void
    {
        $this->user->setEmail('admin@example.nl');
        $this->assertSame('admin@example.nl', $this->user->getEmail());
    }

    public function testSetAndGetPassword(): void
    {
        $this->user->setPassword('hashed_password');
        $this->assertSame('hashed_password', $this->user->getPassword());
    }

    public function testSetAndGetCreatedAt(): void
    {
        $at = new DateTimeImmutable('2025-01-01 00:00:00');
        $this->user->setCreatedAt($at);
        $this->assertSame($at, $this->user->getCreatedAt());
    }

    public function testTheEmailIsTheLoginIdentifierAndTheTwoFactorAddress(): void
    {
        $this->user->setEmail('superadmin@example.nl');
        $this->assertSame('superadmin@example.nl', $this->user->getUserIdentifier());
        $this->assertSame('superadmin@example.nl', $this->user->getTwoFactorEmail());
        $this->assertSame('superadmin@example.nl', $this->user->getTwoFactorAccountName());
    }

    public function testRolesAlwaysContainRoleSuperAdmin(): void
    {
        $this->assertContains('ROLE_SUPER_ADMIN', $this->user->getRoles());
    }

    public function testEraseCredentialsDoesNothing(): void
    {
        $this->user->setPassword('secret');
        $this->user->eraseCredentials();
        $this->assertSame('secret', $this->user->getPassword());
    }

    public function testSetterReturnsSelf(): void
    {
        $this->assertSame($this->user, $this->user->setEmail('x@example.nl'));
        $this->assertSame($this->user, $this->user->setPassword('y'));
        $this->assertSame($this->user, $this->user->setCreatedAt(new DateTimeImmutable()));
    }
}
