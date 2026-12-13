<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\SuperAdmin;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command after migration Version20261211090000; TwoFactorMigrationTest runs it before that migration.
 */
class ChangeSuperAdminEmailCommandTest extends KernelTestCase
{
    private Connection $connection;

    /**
     * @var list<int>
     */
    private array $superAdminUserIds = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = static::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->superAdminUserIds as $superAdminUserId) {
            $this->connection->executeStatement('DELETE FROM super_admin_users WHERE id = ?', [$superAdminUserId]);
        }

        parent::tearDown();
    }

    public function testChangesTheEmailAddress(): void
    {
        $current = $this->uniqueAddress('old');
        $new = $this->uniqueAddress('new');
        $superAdminUserId = $this->insertSuperAdminUser($current);

        $tester = $this->runCommand($current, sprintf(' %s ', $new));

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($new, $this->emailOf($superAdminUserId));
    }

    public function testRefusesAnAddressThatIsNotValid(): void
    {
        $current = $this->uniqueAddress('old');
        $superAdminUserId = $this->insertSuperAdminUser($current);

        $tester = $this->runCommand($current, 'rick');

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('geen geldig e-mailadres', $tester->getDisplay());
        $this->assertSame($current, $this->emailOf($superAdminUserId));
    }

    public function testRefusesTheAddressOfAnotherSuperAdmin(): void
    {
        $current = $this->uniqueAddress('old');
        $taken = $this->uniqueAddress('taken');
        $superAdminUserId = $this->insertSuperAdminUser($current);
        $this->insertSuperAdminUser($taken);

        $tester = $this->runCommand($current, strtoupper($taken));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame($current, $this->emailOf($superAdminUserId));
    }

    public function testFailsForAnUnknownSuperAdmin(): void
    {
        $tester = $this->runCommand($this->uniqueAddress('unknown'), $this->uniqueAddress('new'));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Geen super-admin gevonden', $tester->getDisplay());
    }

    /**
     * @param string $current The current address.
     * @param string $email   The new address.
     */
    private function runCommand(string $current, string $email): CommandTester
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find('bundle:super-admin:change-email'));
        $tester->execute(['current' => $current, 'email' => $email]);

        return $tester;
    }

    /**
     * @param string $email The address.
     *
     * @return int The id of the inserted super admin.
     */
    private function insertSuperAdminUser(string $email): int
    {
        $this->connection->insert('super_admin_users', [
            'email' => $email,
            'password' => 'hash',
            'created_at' => '2026-12-13 10:00:00',
        ]);
        $superAdminUserId = (int) $this->connection->lastInsertId();
        $this->superAdminUserIds[] = $superAdminUserId;

        return $superAdminUserId;
    }

    /**
     * @param int $superAdminUserId The super admin.
     */
    private function emailOf(int $superAdminUserId): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT email FROM super_admin_users WHERE id = ?',
            [$superAdminUserId],
        );
    }

    /**
     * @param string $prefix Says what the address is for.
     */
    private function uniqueAddress(string $prefix): string
    {
        return sprintf('change-email-%s-%s@example.com', $prefix, uniqid());
    }
}
