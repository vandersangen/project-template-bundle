<?php

declare(strict_types=1);

namespace DoctrineMigrations\ProjectTemplateBundle;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Moves two-factor authentication out of the users table into tables of its own (docs/two-factor.md).
 *
 * two_factor_methods holds the one method of a user or a super admin (TOTP or a code by mail), confirmed or still
 * being set up; two_factor_codes holds the codes sent by mail, as keyed hashes. Every user with TOTP switched on is
 * copied into two_factor_methods as a confirmed TOTP method with the same encrypted secret and backup code hashes;
 * a setup that was started but not confirmed (totp_pending_secret) is dropped. Then the users.totp_* columns go.
 * super_admin_users gets an optional email for a code by mail.
 *
 * down() puts the columns back and copies confirmed TOTP methods of users back into them; methods by mail, those of
 * super admins and every code are lost.
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Move two-factor authentication into two_factor_methods and two_factor_codes, add super_admin_users.email';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE two_factor_methods (
            id INT AUTO_INCREMENT NOT NULL,
            user_id INT DEFAULT NULL,
            super_admin_user_id INT DEFAULT NULL,
            method VARCHAR(20) NOT NULL,
            totp_secret VARCHAR(255) DEFAULT NULL,
            backup_codes JSON DEFAULT NULL,
            confirmed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_two_factor_methods_user (user_id),
            UNIQUE INDEX uniq_two_factor_methods_super_admin_user (super_admin_user_id),
            PRIMARY KEY (id),
            CONSTRAINT fk_two_factor_methods_user FOREIGN KEY (user_id)
                REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_two_factor_methods_super_admin_user FOREIGN KEY (super_admin_user_id)
                REFERENCES super_admin_users (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');

        $this->addSql('CREATE TABLE two_factor_codes (
            id INT AUTO_INCREMENT NOT NULL,
            user_id INT DEFAULT NULL,
            super_admin_user_id INT DEFAULT NULL,
            purpose VARCHAR(20) NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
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

        $this->addSql('ALTER TABLE super_admin_users ADD email VARCHAR(180) DEFAULT NULL');

        $this->addSql("INSERT INTO two_factor_methods (user_id, method, totp_secret, backup_codes, confirmed_at, created_at)
            SELECT id, 'totp', totp_secret, totp_backup_codes, NOW(), NOW()
            FROM users
            WHERE totp_enabled = 1 AND totp_secret IS NOT NULL");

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
            INNER JOIN two_factor_methods method ON method.user_id = users.id
            SET users.totp_enabled = 1, users.totp_secret = method.totp_secret, users.totp_backup_codes = method.backup_codes
            WHERE method.method = 'totp' AND method.confirmed_at IS NOT NULL AND method.totp_secret IS NOT NULL");

        $this->addSql('DROP TABLE two_factor_codes');
        $this->addSql('DROP TABLE two_factor_methods');
        $this->addSql('ALTER TABLE super_admin_users DROP COLUMN email');
    }
}
