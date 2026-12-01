<?php

declare(strict_types=1);

namespace XDep\RagBundle\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Таблицы модуля RAG: фрагменты базы знаний, состояние источников, вопросы без ответа.
 */
final class Version20261116180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'x-dep/rag-bundle: индекс базы знаний и вопросы без ответа';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof SQLitePlatform,
            'x-dep/rag-bundle поддерживает MySQL 8 (и SQLite для тестов). Платформа '.$platform::class.' не поддерживается.',
        );

        $fragment = $schema->createTable('xdep_rag_fragment');
        $fragment->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $fragment->addColumn('source', Types::STRING, ['length' => 64]);
        $fragment->addColumn('record_id', Types::STRING, ['length' => 64]);
        $fragment->addColumn('position', Types::SMALLINT);
        $fragment->addColumn('title', Types::STRING, ['length' => 255]);
        $fragment->addColumn('url', Types::STRING, ['length' => 512, 'notnull' => false]);
        $fragment->addColumn('text', Types::TEXT);
        $fragment->addColumn('terms', Types::TEXT);
        $fragment->addColumn('length', Types::INTEGER);
        $fragment->addColumn('valid_from', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $fragment->addColumn('valid_until', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $fragment->setPrimaryKey(['id']);
        $fragment->addIndex(['source'], 'xdep_rag_fragment_source');

        $source = $schema->createTable('xdep_rag_source');
        $source->addColumn('source', Types::STRING, ['length' => 64]);
        $source->addColumn('indexed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $source->addColumn('records', Types::INTEGER);
        $source->addColumn('fragments', Types::INTEGER);
        $source->addColumn('words', Types::STRING, ['length' => 32, 'notnull' => false]);
        $source->addColumn('error', Types::STRING, ['length' => 500, 'notnull' => false]);
        $source->addColumn('failed_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $source->setPrimaryKey(['source']);

        $gap = $schema->createTable('xdep_rag_gap');
        $gap->addColumn('id', Types::BIGINT, ['autoincrement' => true]);
        $gap->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $gap->addColumn('skill', Types::STRING, ['length' => 64]);
        $gap->addColumn('turn_id', Types::STRING, ['length' => 36]);
        $gap->addColumn('reason', Types::STRING, ['length' => 32]);
        $gap->addColumn('question', Types::STRING, ['length' => 500]);
        $gap->addColumn('signature', Types::STRING, ['length' => 32]);
        $gap->addColumn('found', Types::SMALLINT);
        $gap->addColumn('nearest', Types::STRING, ['length' => 255, 'notnull' => false]);
        $gap->setPrimaryKey(['id']);
        $gap->addIndex(['created_at'], 'xdep_rag_gap_created');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('xdep_rag_gap');
        $schema->dropTable('xdep_rag_source');
        $schema->dropTable('xdep_rag_fragment');
    }
}
