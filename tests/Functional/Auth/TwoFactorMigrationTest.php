<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * Migrates the test database down to the version before Version20261211090000 and up again, to check that the
 * TOTP data on users is moved into two_factor_user_settings and that the username of a super admin becomes its email
 * address. The database is always left migrated up.
 */
class TwoFactorMigrationTest extends KernelTestCase
{
    private const string VERSION_BEFORE = 'DoctrineMigrations\ProjectTemplateBundle\Version20261019120000';

    private Connection $connection;

    /**
     * @var list<string>
     */
    private array $emails = [];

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
        // Super admins go first: a username that is no email address would stop the migration up.
        foreach ($this->superAdminUserIds as $superAdminUserId) {
            $this->connection->executeStatement('DELETE FROM super_admin_users WHERE id = ?', [$superAdminUserId]);
        }

        $this->migrateTo('latest');

        foreach ($this->emails as $email) {
            $this->connection->executeStatement('DELETE FROM users WHERE email = ?', [$email]);
        }

        parent::tearDown();
    }

    public function testMigrationMovesEnabledTotpUsersWithoutTheirBackupCodes(): void
    {
        $this->migrateTo(self::VERSION_BEFORE);

        $enabledEmail = $this->insertUser(true, 'encrypted-secret', '["hash-1","hash-2"]');
        $disabledEmail = $this->insertUser(false, null, null);

        $this->migrateTo('latest');

        $enabledSetting = $this->connection->fetchAssociative(
            'SELECT setting.id, method_type.cid, setting.totp_secret, setting.confirmed_at
            FROM two_factor_user_settings setting
            INNER JOIN two_factor_method_types method_type ON method_type.id = setting.method_type_id
            INNER JOIN users owner ON owner.id = setting.user_id
            WHERE owner.email = ?',
            [$enabledEmail],
        );
        $disabledSettingCount = $this->connection->fetchOne(
            'SELECT COUNT(1)
            FROM two_factor_user_settings setting
            INNER JOIN users owner ON owner.id = setting.user_id
            WHERE owner.email = ?',
            [$disabledEmail],
        );

        $this->assertIsArray($enabledSetting);
        $this->assertSame('totp', $enabledSetting['cid']);
        $this->assertSame('encrypted-secret', $enabledSetting['totp_secret']);
        $this->assertNotNull($enabledSetting['confirmed_at']);
        $this->assertSame(0, (int) $disabledSettingCount);
        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_backup_codes WHERE two_factor_user_setting_id = ?',
            [$enabledSetting['id']],
        ));
    }

    public function testMigrationAddsBothMethodTypes(): void
    {
        $cids = $this->connection->fetchFirstColumn('SELECT cid FROM two_factor_method_types ORDER BY cid');

        $this->assertSame(['email', 'totp'], $cids);
    }

    public function testMigrationTurnsTheUsernameOfASuperAdminIntoItsEmail(): void
    {
        $this->migrateTo(self::VERSION_BEFORE);
        $superAdminUserId = $this->insertSuperAdminUser('rick@example.com');

        $this->migrateTo('latest');

        $this->assertSame('rick@example.com', $this->connection->fetchOne(
            'SELECT email FROM super_admin_users WHERE id = ?',
            [$superAdminUserId],
        ));
    }

    public function testMigrationStopsForAUsernameThatIsNoEmailAddressUntilItIsChanged(): void
    {
        $this->migrateTo(self::VERSION_BEFORE);
        $superAdminUserId = $this->insertSuperAdminUser('rick');

        $failure = $this->failureOfMigratingTo('latest');

        $this->assertStringContainsString(sprintf('#%d "rick"', $superAdminUserId), $failure);
        $this->assertStringContainsString('bundle:super-admin:change-email', $failure);
        $this->assertSame('rick', $this->connection->fetchOne(
            'SELECT username FROM super_admin_users WHERE id = ?',
            [$superAdminUserId],
        ));
        $this->assertFalse($this->connection->fetchOne('SHOW TABLES LIKE ?', ['two_factor_user_settings']));

        $this->runChangeEmail('rick', 'rick@example.com');
        $this->migrateTo('latest');

        $this->assertSame('rick@example.com', $this->connection->fetchOne(
            'SELECT email FROM super_admin_users WHERE id = ?',
            [$superAdminUserId],
        ));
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
     * @param string $username The username, before the migration.
     *
     * @return int The id of the inserted super admin.
     */
    private function insertSuperAdminUser(string $username): int
    {
        $this->connection->insert('super_admin_users', [
            'username' => $username,
            'password' => 'hash',
            'created_at' => '2026-12-13 10:00:00',
        ]);
        $superAdminUserId = (int) $this->connection->lastInsertId();
        $this->superAdminUserIds[] = $superAdminUserId;

        return $superAdminUserId;
    }

    /**
     * @param string $current The current username or address.
     * @param string $email   The new address.
     */
    private function runChangeEmail(string $current, string $email): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find('bundle:super-admin:change-email'));
        $exitCode = $tester->execute(['current' => $current, 'email' => $email]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
    }

    /**
     * @param string $version The version to migrate to, or 'latest'.
     *
     * @return string The message of the failed migration.
     */
    private function failureOfMigratingTo(string $version): string
    {
        self::ensureKernelShutdown();
        $kernel = self::bootKernel();
        $this->connection = static::getContainer()->get(Connection::class);

        $application = new Application($kernel);
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('doctrine:migrations:migrate'));

        try {
            $exitCode = $tester->execute(['version' => $version], ['interactive' => false]);
        } catch (Throwable $exception) {
            return $exception->getMessage();
        }

        $this->assertNotSame(Command::SUCCESS, $exitCode, 'The migration was expected to stop.');

        return $tester->getDisplay();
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
