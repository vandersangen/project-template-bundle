<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use VanDerSangen\ProjectTemplateBundle\Auth\Command\ResetTwoFactorCommand;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorResetService;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

class ResetTwoFactorCommandTest extends TestCase
{
    public function testResetsTheTwoFactorOfAUserFoundByEmail(): void
    {
        $user = new User();
        $userService = $this->createMock(UserService::class);
        $userService->method('findByEmail')->with('jan@example.com')->willReturn($user);
        $resetService = $this->createMock(TwoFactorResetService::class);
        $resetService->expects($this->once())->method('resetTwoFactorOf')->with($user);
        $tester = new CommandTester(
            new ResetTwoFactorCommand($userService, $this->createMock(SuperAdminUserRepository::class), $resetService),
        );

        $tester->execute(['owner' => 'user', 'identifier' => 'jan@example.com']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString(
            'Tweestapsverificatie van jan@example.com is uitgezet',
            $tester->getDisplay(),
        );
    }

    public function testResetsTheTwoFactorOfASuperAdminFoundByEmail(): void
    {
        $superAdmin = new SuperAdminUser();
        $repository = $this->createMock(SuperAdminUserRepository::class);
        $repository->method('findByEmail')->with('rick@example.com')->willReturn($superAdmin);
        $resetService = $this->createMock(TwoFactorResetService::class);
        $resetService->expects($this->once())->method('resetTwoFactorOf')->with($superAdmin);
        $tester = new CommandTester(
            new ResetTwoFactorCommand($this->createMock(UserService::class), $repository, $resetService),
        );

        $tester->execute(['owner' => 'super-admin', 'identifier' => 'rick@example.com']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString(
            'Tweestapsverificatie van rick@example.com is uitgezet',
            $tester->getDisplay(),
        );
    }

    public function testFailsForAnUnknownIdentifier(): void
    {
        $resetService = $this->createMock(TwoFactorResetService::class);
        $resetService->expects($this->never())->method('resetTwoFactorOf');
        $tester = new CommandTester(new ResetTwoFactorCommand(
            $this->createMock(UserService::class),
            $this->createMock(SuperAdminUserRepository::class),
            $resetService,
        ));

        $tester->execute(['owner' => 'user', 'identifier' => 'niemand@example.com']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Geen gebruiker gevonden met niemand@example.com', $tester->getDisplay());
    }

    public function testFailsForAnUnknownOwnerType(): void
    {
        $tester = new CommandTester(new ResetTwoFactorCommand(
            $this->createMock(UserService::class),
            $this->createMock(SuperAdminUserRepository::class),
            $this->createMock(TwoFactorResetService::class),
        ));

        $tester->execute(['owner' => 'robot', 'identifier' => 'x']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    }
}
