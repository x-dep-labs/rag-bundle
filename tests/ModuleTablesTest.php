<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\TestCase;
use XDep\RagBundle\Doctrine\ModuleTables;

final class ModuleTablesTest extends TestCase
{
    public function testRepeatedEventsDescribeEachSchemaOnce(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $listener = new ModuleTables($connection);
        $manager = self::createStub(EntityManagerInterface::class);

        foreach ([new Schema(), new Schema()] as $schema) {
            $listener->postGenerateSchema(new GenerateSchemaEventArgs($manager, $schema));
            $fragment = $schema->getTable('xdep_rag_fragment');
            $listener->postGenerateSchema(new GenerateSchemaEventArgs($manager, $schema));

            self::assertSame($fragment, $schema->getTable('xdep_rag_fragment'));
            self::assertTrue($schema->hasTable('xdep_rag_source'));
            self::assertTrue($schema->hasTable('xdep_rag_gap'));
        }
    }
}
