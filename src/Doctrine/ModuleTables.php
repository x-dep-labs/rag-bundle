<?php

declare(strict_types=1);

namespace XDep\RagBundle\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Psr\Log\NullLogger;

/**
 * Сообщает Doctrine о таблицах модуля. У них нет сущностей, и без этого сравнение схемы проекта
 * с базой предложило бы их удалить.
 *
 * Описание таблиц одно — миграции модуля. Поэтому в них используется только объект схемы, без сырого SQL.
 */
final class ModuleTables
{
    /** @var \WeakMap<Schema, true> */
    private readonly \WeakMap $applied;

    public function __construct(private readonly Connection $db)
    {
        $this->applied = new \WeakMap();
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        // ORM 3.7.0 отправляет событие дважды для одного объекта схемы.
        $schema = $args->getSchema();
        if (isset($this->applied[$schema])) {
            return;
        }

        foreach (glob(\dirname(__DIR__, 2).'/migrations/Version*.php') ?: [] as $file) {
            require_once $file;
            /** @var class-string<AbstractMigration> $migration в каталоге migrations только миграции модуля */
            $migration = 'XDep\RagBundle\Migrations\\'.basename($file, '.php');
            (new $migration($this->db, new NullLogger()))->up($schema);
        }
        $this->applied[$schema] = true;
    }
}
