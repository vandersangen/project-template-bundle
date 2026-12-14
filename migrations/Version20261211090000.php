<?php

declare(strict_types=1);

namespace DoctrineMigrations\ProjectTemplateBundle;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Moves two-factor authentication out of the users table into tables of its own, and makes the login of a super admin
 * an email address (docs/two-factor.md).
 *
 * - two_factor_method_types holds the kinds of method (`totp`, `email`); this migration inserts both, and the master
 *   data of the Auth module keeps them up to date.
 * - two_factor_user_settings holds the one setting of a user or a super admin, confirmed or still being set up, with
 *   the time step of the last TOTP code accepted (last_totp_step), so a code is not accepted twice.
 * - two_factor_backup_codes holds the backup codes of a setting, one row per code, as keyed hashes.
 * - two_factor_codes holds the codes sent by mail, as keyed hashes; a code to confirm an action also the keyed hash
 *   of that action (context_hash).
 * - two_factor_used_confirmations holds the nonces of accepted proofs of a confirmed action, until they expire.
 *
 * Every user with TOTP switched on is copied into two_factor_user_settings as a confirmed TOTP setting with the same
 * encrypted secret. The backup codes are not: they were bcrypt hashes, which cannot be turned into keyed hashes, so
 * they lapse and the user makes new ones. A setup that was started but not confirmed (totp_pending_secret) is dropped.
 * Then the users.totp_* columns go.
 *
 * super_admin_users.username becomes super_admin_users.email. The migration stops before changing anything when a
 * super admin has a username that is not a valid email address; change it first with
 * `bin/console bundle:super-admin:change-email <username> <email address>`.
 *
 * down() puts the columns back and copies confirmed TOTP settings of users back into them, without backup codes;
 * settings by mail, those of super admins, every backup code, every code by mail and every used confirmation are
 * lost. The email addresses of super admins stay, as their username.
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move two-factor authentication into tables of its own, super_admin_users.username becomes email';
    }

    public function up(Schema $schema): void
    {
        $this->abortUnlessEverySuperAdminHasAnEmailAddress();

        $this->addSql('CREATE TABLE two_factor_method_types (
            id INT AUTO_INCREMENT NOT NULL,
            cid VARCHAR(20) NOT NULL,
            name VARCHAR(100) NOT NULL,
            UNIQUE INDEX uniq_two_factor_method_types_cid (cid),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql("INSERT INTO two_factor_method_types (cid, name)
            VALUES ('totp', 'Authenticator-app'), ('email', 'Code per mail')");

        $this->addSql('CREATE TABLE two_factor_user_settings (
            id INT AUTO_INCREMENT NOT NULL,
            user_id INT DEFAULT NULL,
            super_admin_user_id INT DEFAULT NULL,
            method_type_id INT NOT NULL,
            totp_secret VARCHAR(255) DEFAULT NULL,
            last_totp_step INT DEFAULT NULL,
            confirmed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_two_factor_user_settings_user (user_id),
            UNIQUE INDEX uniq_two_factor_user_settings_super_admin_user (super_admin_user_id),
            INDEX idx_two_factor_user_settings_method_type (method_type_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_two_factor_user_settings_user FOREIGN KEY (user_id)
                REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_two_factor_user_settings_super_admin_user FOREIGN KEY (super_admin_user_id)
                REFERENCES super_admin_users (id) ON DELETE CASCADE,
            CONSTRAINT fk_two_factor_user_settings_method_type FOREIGN KEY (method_type_id)
                REFERENCES two_factor_method_types (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql('CREATE TABLE two_factor_backup_codes (
            id INT AUTO_INCREMENT NOT NULL,
            two_factor_user_setting_id INT NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_two_factor_backup_codes_setting_hash (two_factor_user_setting_id, code_hash),
            PRIMARY KEY (id),
            CONSTRAINT fk_two_factor_backup_codes_setting FOREIGN KEY (two_factor_user_setting_id)
                REFERENCES two_factor_user_settings (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql('CREATE TABLE two_factor_codes (
            id INT AUTO_INCREMENT NOT NULL,
            user_id INT DEFAULT NULL,
            super_admin_user_id INT DEFAULT NULL,
            purpose VARCHAR(20) NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
            context_hash VARCHAR(64) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            attempts INT NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_two_factor_codes_user_created (user_id, created_at),
            INDEX idx_two_factor_codes_super_admin_user_created (super_admin_user_id, created_at),
            PRIMARY KEY (id),
            CONSTRAINT fk_two_factor_codes_user FOREIGN KEY (user_id)
                REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_two_factor_codes_super_admin_user FOREIGN KEY (super_admin_user_id)
                REFERENCES super_admin_users (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql('CREATE TABLE two_factor_used_confirmations (
            id INT AUTO_INCREMENT NOT NULL,
            nonce VARCHAR(32) NOT NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_two_factor_used_confirmations_nonce (nonce),
            INDEX idx_two_factor_used_confirmations_expires (expires_at),
            PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql('ALTER TABLE super_admin_users
            RENAME COLUMN username TO email,
            RENAME INDEX uniq_1eb5d2e0f85e0677 TO uniq_super_admin_users_email');

        $this->addSql("INSERT INTO two_factor_user_settings (user_id, method_type_id, totp_secret, confirmed_at, created_at)
            SELECT users.id, method_type.id, users.totp_secret, NOW(), NOW()
            FROM users
            INNER JOIN two_factor_method_types method_type ON method_type.cid = 'totp'
            WHERE users.totp_enabled = 1 AND users.totp_secret IS NOT NULL");

        $this->addSql('ALTER TABLE users
            DROP COLUMN totp_enabled,
            DROP COLUMN totp_secret,
            DROP COLUMN totp_pending_secret,
            DROP COLUMN totp_backup_codes');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users
            ADD totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
            ADD totp_secret VARCHAR(255) DEFAULT NULL,
            ADD totp_pending_secret VARCHAR(255) DEFAULT NULL,
            ADD totp_backup_codes JSON DEFAULT NULL');

        $this->addSql("UPDATE users
            INNER JOIN two_factor_user_settings setting ON setting.user_id = users.id
            INNER JOIN two_factor_method_types method_type ON method_type.id = setting.method_type_id
            SET users.totp_enabled = 1, users.totp_secret = setting.totp_secret
            WHERE method_type.cid = 'totp' AND setting.confirmed_at IS NOT NULL AND setting.totp_secret IS NOT NULL");

        $this->addSql('DROP TABLE two_factor_used_confirmations');
        $this->addSql('DROP TABLE two_factor_codes');
        $this->addSql('DROP TABLE two_factor_backup_codes');
        $this->addSql('DROP TABLE two_factor_user_settings');
        $this->addSql('DROP TABLE two_factor_method_types');

        $this->addSql('ALTER TABLE super_admin_users
            RENAME INDEX uniq_super_admin_users_email TO UNIQ_1EB5D2E0F85E0677,
            RENAME COLUMN email TO username');
    }

    /**
     * The username of a super admin becomes the email address; a migration cannot make one up, so every username must
     * already be one. Read before any statement runs, so a refused migration changes nothing.
     */
    private function abortUnlessEverySuperAdminHasAnEmailAddress(): void
    {
        $superAdmins = $this->connection->fetchAllAssociative(
            'SELECT id, username FROM super_admin_users ORDER BY id',
        );
        $withoutEmailAddress = [];

        foreach ($superAdmins as $superAdmin) {
            if (filter_var((string) $superAdmin['username'], FILTER_VALIDATE_EMAIL) === false) {
                $withoutEmailAddress[] = sprintf('#%d "%s"', (int) $superAdmin['id'], (string) $superAdmin['username']);
            }
        }

        $this->abortIf(
            $withoutEmailAddress !== [],
            sprintf(
                'The username of a super admin becomes the email address, but these are not one: %s. %s',
                implode(', ', $withoutEmailAddress),
                'Change each first with: bin/console bundle:super-admin:change-email <username> <email address>.',
            ),
        );
    }
}
