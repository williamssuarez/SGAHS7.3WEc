<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20260930032414 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE hospitalizaciones ADD hospital_destino VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE hospitalizaciones ADD motivo_traslado TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE hospitalizaciones ADD fecha_muerte TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE visita_hospitalaria ALTER identificacion_visitante DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE SCHEMA public');
        $this->addSql('ALTER TABLE hospitalizaciones DROP hospital_destino');
        $this->addSql('ALTER TABLE hospitalizaciones DROP motivo_traslado');
        $this->addSql('ALTER TABLE hospitalizaciones DROP fecha_muerte');
        $this->addSql('ALTER TABLE visita_hospitalaria ALTER identificacion_visitante SET DEFAULT \'N/A\'');
    }
}
