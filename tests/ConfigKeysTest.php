<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use XDep\RagBundle\XDepRagBundle;

final class ConfigKeysTest extends TestCase
{
    /** Модуль всегда пользуется соединением Doctrine по умолчанию: ключа connection нет. */
    public function testConnectionKeyIsNotAnOption(): void
    {
        $tree = (new XDepRagBundle())->getContainerExtension()->getConfiguration([], new ContainerBuilder())->getConfigTreeBuilder()->buildTree();

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "connection"');
        (new Processor())->process($tree, [['connection' => 'other']]);
    }
}
