<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260929030953 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE consulta ADD doctor_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE consulta ADD CONSTRAINT FK_A6FE3FDE87F4FB17 FOREIGN KEY (doctor_id) REFERENCES internal_profile (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_A6FE3FDE87F4FB17 ON consulta (doctor_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE SCHEMA public');
        $this->addSql('ALTER TABLE consulta DROP CONSTRAINT FK_A6FE3FDE87F4FB17');
        $this->addSql('DROP INDEX IDX_A6FE3FDE87F4FB17');
        $this->addSql('ALTER TABLE consulta DROP doctor_id');
    }
}
