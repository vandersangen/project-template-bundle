<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Migrates the test database down to the version before Version20261211090000 and up again, to check that the
 * TOTP data on users is moved into two_factor_methods. The database is always left migrated up.
 */
class TwoFactorMigrationTest extends KernelTestCase
{
    private const string VERSION_BEFORE = 'DoctrineMigrations\ProjectTemplateBundle\Version20261019120000';

    private Connection $connection;

    /**
     * @var list<string>
     */
    private array $emails = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $this->connection = static::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        $this->migrateTo('latest');

        foreach ($this->emails as $email) {
            $this->connection->executeStatement('DELETE FROM users WHERE email = ?', [$email]);
        }

        parent::tearDown();
    }

    public function testMigrationMovesEnabledTotpUsers(): void
    {
        $this->migrateTo(self::VERSION_BEFORE);

        $enabledEmail = $this->insertUser(true, 'encrypted-secret', '["hash-1","hash-2"]');
        $disabledEmail = $this->insertUser(false, null, null);

        $this->migrateTo('latest');

        $enabledMethod = $this->connection->fetchAssociative(
            'SELECT method.method, method.totp_secret, method.backup_codes, method.confirmed_at
            FROM two_factor_methods method
            INNER JOIN users owner ON owner.id = method.user_id
            WHERE owner.email = ?',
            [$enabledEmail],
        );
        $disabledMethodCount = $this->connection->fetchOne(
            'SELECT COUNT(1)
            FROM two_factor_methods method
            INNER JOIN users owner ON owner.id = method.user_id
            WHERE owner.email = ?',
            [$disabledEmail],
        );

        $this->assertIsArray($enabledMethod);
        $this->assertSame('totp', $enabledMethod['method']);
        $this->assertSame('encrypted-secret', $enabledMethod['totp_secret']);
        $this->assertSame(['hash-1', 'hash-2'], json_decode((string) $enabledMethod['backup_codes'], true));
        $this->assertNotNull($enabledMethod['confirmed_at']);
        $this->assertSame(0, (int) $disabledMethodCount);
    }

    /**
     * @param bool        $totpEnabled     Whether 2FA is on.
     * @param string|null $totpSecret      The encrypted secret.
     * @param string|null $totpBackupCodes The backup code hashes as JSON.
     *
     * @return string The email address of the inserted user.
     */
    private function insertUser(bool $totpEnabled, ?string $totpSecret, ?string $totpBackupCodes): string
    {
        $email = sprintf('two-factor-migration-%s@example.com', uniqid('', true));
        $this->emails[] = $email;

        $this->connection->insert('users', [
            'email' => $email,
            'password' => 'hash',
            'first_name' => 'Two',
            'last_name' => 'Factor',
            'created_at' => '2026-12-12 10:00:00',
            'totp_enabled' => $totpEnabled ? 1 : 0,
            'totp_secret' => $totpSecret,
            'totp_backup_codes' => $totpBackupCodes,
        ]);

        return $email;
    }

    /**
     * Leaves a freshly booted kernel, and the connection of it in $this->connection.
     *
     * @param string $version The version to migrate to, or 'latest'.
     */
    private function migrateTo(string $version): void
    {
        // Doctrine Migrations freezes a migration once it ran, so each run gets a freshly booted kernel.
        self::ensureKernelShutdown();
        $kernel = self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);

        $application = new Application($kernel);
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find('doctrine:migrations:migrate'));
        $exitCode = $tester->execute(['version' => $version], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
    }
}
