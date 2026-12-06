<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260928193718 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX uniq_57b3e76616a490ec');
        $this->addSql('ALTER TABLE citas_configuraciones ADD is_active BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE citas_configuraciones ALTER is_active DROP DEFAULT');
        $this->addSql('ALTER TABLE citas_configuraciones ADD descripcion TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE citas_configuraciones ALTER especialidad_id SET NOT NULL');
        $this->addSql('CREATE INDEX IDX_57B3E76616A490EC ON citas_configuraciones (especialidad_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE SCHEMA public');
        $this->addSql('DROP INDEX IDX_57B3E76616A490EC');
        $this->addSql('ALTER TABLE citas_configuraciones DROP is_active');
        $this->addSql('ALTER TABLE citas_configuraciones DROP descripcion');
        $this->addSql('CREATE UNIQUE INDEX uniq_57b3e76616a490ec ON citas_configuraciones (especialidad_id)');
    }
}
