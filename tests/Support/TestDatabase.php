<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use Psr\Log\NullLogger;

/**
 * База в памяти с таблицами модуля. Таблицы создают те же миграции, что и на настоящей базе.
 */
final class TestDatabase
{
    /**
     * @param array<string, mixed> $params дополнительные параметры соединения, например wrapperClass
     */
    public static function create(array $params = []): Connection
    {
        return self::install(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true] + $params));
    }

    /**
     * Настоящая MySQL для группы тестов mysql: адрес в XDEP_TEST_MYSQL_URL (mysql://user:pass@host:3306/db).
     * Таблицы модуля пересоздаются, другие таблицы базы не трогаются. Без адреса тест падает, а не пропускается.
     */
    public static function mysql(): Connection
    {
        $connection = self::mysqlConnection();
        foreach ($connection->createSchemaManager()->listTableNames() as $table) {
            if (str_starts_with($table, 'xdep_rag_')) {
                $connection->executeStatement('DROP TABLE '.$table);
            }
        }

        return self::install($connection);
    }

    /** Новое соединение с той же MySQL: у каждого параллельного процесса — своё. */
    public static function mysqlConnection(): Connection
    {
        $url = getenv('XDEP_TEST_MYSQL_URL');
        if (!\is_string($url) || '' === $url) {
            throw new \RuntimeException('Группе mysql нужен адрес базы в XDEP_TEST_MYSQL_URL.');
        }

        return DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));
    }

    /** Схема, к которой приводят все миграции модуля по порядку. */
    public static function schema(Connection $connection): Schema
    {
        $schema = new Schema();
        foreach (self::migrations($connection) as $migration) {
            $migration->up($schema);
        }

        return $schema;
    }

    /** @return list<\Doctrine\Migrations\AbstractMigration> */
    public static function migrations(Connection $connection): array
    {
        $files = glob(\dirname(__DIR__, 2).'/migrations/Version*.php') ?: [];
        sort($files);
        $migrations = [];
        foreach ($files as $file) {
            require_once $file;
            $class = 'XDep\RagBundle\Migrations\\'.basename($file, '.php');
            $migrations[] = new $class($connection, new NullLogger());
        }

        return $migrations;
    }

    private static function install(Connection $connection): Connection
    {
        foreach (self::schema($connection)->toSql($connection->getDatabasePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }

        return $connection;
    }
}
