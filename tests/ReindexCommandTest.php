<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use XDep\RagBundle\Command\ReindexCommand;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class ReindexCommandTest extends TestCase
{
    private Connection $db;
    private Index $index;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->index = new Index($this->db, new Words(), new MockClock('2026-11-16 12:00:00'), 200);
    }

    public function testRebuildsAllSourcesAndSucceeds(): void
    {
        $tester = $this->tester(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]), new ListSource('pickup_points', [new Record('7', 'Парковая', 'Адрес.')]));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('articles: записей 1, фрагментов 1.', $tester->getDisplay());
        self::assertStringContainsString('pickup_points: записей 1, фрагментов 1.', $tester->getDisplay());
        self::assertSame(['articles', 'pickup_points'], array_keys($this->index->states()));
    }

    public function testFailedSourceGivesFailureCodeButOthersAreRebuilt(): void
    {
        $tester = $this->tester(
            new ListSource('articles', [], new \RuntimeException('учётная система не отвечает')),
            new ListSource('pickup_points', [new Record('7', 'Парковая', 'Адрес.')]),
        );

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('articles: не пересобран — учётная система не отвечает', $tester->getDisplay());
        self::assertStringContainsString('pickup_points: записей 1', $tester->getDisplay());
        self::assertSame('учётная система не отвечает', $this->index->states()['articles']['error']);
    }

    public function testUnknownSourceKeyIsFailureAndListsKnownOnes(): void
    {
        $tester = $this->tester(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));

        self::assertSame(Command::FAILURE, $tester->execute(['source' => 'nothing']));
        self::assertStringContainsString('Источника «nothing» нет. Есть: articles.', $tester->getDisplay());
        self::assertSame([], $this->index->states(), 'Ничего не пересобрано');
    }

    public function testOneSourceIsRebuiltAlone(): void
    {
        $tester = $this->tester(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]), new ListSource('pickup_points', [new Record('7', 'Парковая', 'Адрес.')]));

        self::assertSame(Command::SUCCESS, $tester->execute(['source' => 'pickup_points']));
        self::assertSame(['pickup_points'], array_keys($this->index->states()));
    }

    public function testSourcesThatLeftTheProjectAreForgottenOnlyByFullRebuild(): void
    {
        $this->index->rebuild(new ListSource('old', [new Record('1', 'Старое', 'Текст.')]));
        $tester = $this->tester(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));

        self::assertSame(Command::SUCCESS, $tester->execute(['source' => 'articles']));
        self::assertSame(['articles', 'old'], array_keys($this->index->states()), 'Пересборка одного источника чужие не трогает');

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(['articles'], array_keys($this->index->states()), 'Исчезнувший источник забыт');
        self::assertSame(['articles'], $this->db->fetchFirstColumn('SELECT DISTINCT source FROM xdep_rag_fragment'));
    }

    private function tester(ListSource ...$sources): CommandTester
    {
        return new CommandTester(new ReindexCommand(new Sources($sources), $this->index));
    }
}
