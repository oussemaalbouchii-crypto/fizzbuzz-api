<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Counts the successful fizz-buzz requests.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE fizzbuzz_request_stats (
                request_hash  BYTEA       NOT NULL PRIMARY KEY,
                int1          BIGINT      NOT NULL,
                int2          BIGINT      NOT NULL,
                limit_value   BIGINT      NOT NULL,
                str1          TEXT        NOT NULL,
                str2          TEXT        NOT NULL,
                hits          BIGINT      NOT NULL DEFAULT 1 CHECK (hits > 0),
                first_seen_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )
            SQL);
        $this->addSql('CREATE INDEX fizzbuzz_request_stats_top ON fizzbuzz_request_stats (hits DESC, first_seen_at ASC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE fizzbuzz_request_stats');
    }
}
