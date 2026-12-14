<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\SuperAdmin\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets the email address, the login, of a super admin.
 *
 * Works before and after migration Version20261211090000, which turns super_admin_users.username into
 * super_admin_users.email: it goes through DBAL and uses whichever of the two columns the table has. Before that
 * migration it is how a username that is not an email address is changed into one, so the migration can run.
 */
#[AsCommand(
    name: 'bundle:super-admin:change-email',
    description: 'Zet het e-mailadres (de login) van een super-admin, ook vóór migratie Version20261211090000',
)]
final class ChangeSuperAdminEmailCommand extends Command
{
    private const string TABLE = 'super_admin_users';
    private const string COLUMN_BEFORE_MIGRATION = 'username';
    private const string COLUMN_AFTER_MIGRATION = 'email';

    /**
     * @param Connection $connection The database connection.
     */
    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('current', InputArgument::REQUIRED, 'De huidige gebruikersnaam of het huidige e-mailadres')
            ->addArgument('email', InputArgument::REQUIRED, 'Het nieuwe e-mailadres');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $current = trim((string) $input->getArgument('current'));
        $email = trim((string) $input->getArgument('email'));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $io->error(sprintf('"%s" is geen geldig e-mailadres.', $email));

            return Command::FAILURE;
        }

        $column = $this->loginColumn();
        $superAdminId = $this->connection->fetchOne(
            sprintf('SELECT id FROM %s WHERE %s = :current', self::TABLE, $column),
            ['current' => $current],
        );

        if ($superAdminId === false) {
            $io->error(sprintf('Geen super-admin gevonden met "%s".', $current));

            return Command::FAILURE;
        }

        if ($this->isTakenByAnother($column, $email, (int) $superAdminId)) {
            $io->error(sprintf('Een andere super-admin heeft al "%s".', $email));

            return Command::FAILURE;
        }

        $this->connection->executeStatement(
            sprintf('UPDATE %s SET %s = :email WHERE id = :id', self::TABLE, $column),
            ['email' => $email, 'id' => (int) $superAdminId],
            ['email' => Types::STRING, 'id' => Types::INTEGER],
        );

        $io->success(sprintf('Super-admin "%s" logt nu in met "%s".', $current, $email));

        return Command::SUCCESS;
    }

    /**
     * @return string The column that holds the login: username before migration Version20261211090000, email after.
     */
    private function loginColumn(): string
    {
        $columns = $this->connection->createSchemaManager()->listTableColumns(self::TABLE);
        $columnNames = array_map(strtolower(...), array_keys($columns));

        if (in_array(self::COLUMN_AFTER_MIGRATION, $columnNames, true)) {
            return self::COLUMN_AFTER_MIGRATION;
        }

        return self::COLUMN_BEFORE_MIGRATION;
    }

    /**
     * @param string $column       The column that holds the login.
     * @param string $email        The new address.
     * @param int    $superAdminId The super admin that gets it.
     *
     * @return bool Whether another super admin has that login already; compared as the column's collation does.
     */
    private function isTakenByAnother(string $column, string $email, int $superAdminId): bool
    {
        $takenCount = $this->connection->fetchOne(
            sprintf('SELECT COUNT(1) FROM %s WHERE %s = :email AND id <> :id', self::TABLE, $column),
            ['email' => $email, 'id' => $superAdminId],
            ['email' => Types::STRING, 'id' => Types::INTEGER],
        );

        return (int) $takenCount > 0;
    }
}
