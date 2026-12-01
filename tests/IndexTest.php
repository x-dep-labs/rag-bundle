<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class IndexTest extends TestCase
{
    private Connection $db;
    private MockClock $clock;
    private Index $index;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->clock = new MockClock('2026-11-16 12:00:00');
        $this->index = new Index($this->db, new Words(), $this->clock, 200);
    }

    public function testRebuildReplacesFragmentsOfOneSourceOnly(): void
    {
        $articles = new ListSource('articles', [new Record('1', 'Доставка', str_repeat('Курьер привозит технику в удобный день. ', 12))]);
        $this->index->rebuild(new ListSource('pickup_points', [new Record('7', 'Пункт выдачи на Парковой', 'Адрес: ул. Парковая, 14')]));

        self::assertSame(['records' => 1, 'fragments' => 3], $this->index->rebuild($articles));

        $articles->records = [new Record('2', 'Гарантийный ремонт', 'Мастер называет срок после осмотра.')];
        $this->index->rebuild($articles);

        $rows = $this->db->fetchAllAssociative('SELECT source, record_id, position FROM xdep_rag_fragment ORDER BY source, position');
        self::assertSame([
            ['source' => 'articles', 'record_id' => '2', 'position' => 0],
            ['source' => 'pickup_points', 'record_id' => '7', 'position' => 0],
        ], array_map(static fn (array $r): array => ['source' => $r['source'], 'record_id' => $r['record_id'], 'position' => (int) $r['position']], $rows));

        $state = $this->index->states()['articles'];
        self::assertSame(1, $state['records']);
        self::assertSame(1, $state['fragments']);
        self::assertSame('2026-11-16 12:00:00', $state['indexed_at']);
        self::assertNull($state['error']);
    }

    public function testFailedRebuildKeepsOldFragmentsAndIsVisible(): void
    {
        $source = new ListSource('articles', [
            new Record('1', 'Доставка', 'Курьер привозит технику на дом.'),
            new Record('2', 'Гарантийный ремонт', 'Мастер называет срок после осмотра.'),
        ]);
        $this->index->rebuild($source);

        $this->clock->modify('2026-11-17 09:00:00');
        $source->failure = new \RuntimeException('учётная система не отвечает');
        try {
            $this->index->rebuild($source);
            self::fail('Сбой чтения источника должен дойти до вызывающего кода.');
        } catch (\RuntimeException $error) {
            self::assertSame('учётная система не отвечает', $error->getMessage());
        }

        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_fragment'), 'Поиск продолжает работать по прежним фрагментам');
        self::assertCount(1, (new Search($this->index, new Words()))->find('мастер'));
        $state = $this->index->states()['articles'];
        self::assertSame('учётная система не отвечает', $state['error']);
        self::assertSame('2026-11-17 09:00:00', $state['failed_at']);
        self::assertSame('2026-11-16 12:00:00', $state['indexed_at'], 'Видно, что индекс старше сбоя');

        $source->failure = null;
        $this->index->rebuild($source);
        self::assertNull($this->index->states()['articles']['error'], 'Удачная пересборка снимает отметку о сбое');
    }

    public function testFirstRebuildFailureIsRecordedToo(): void
    {
        try {
            $this->index->rebuild(new ListSource('articles', [], new \RuntimeException('нет доступа')));
            self::fail('Ожидался сбой.');
        } catch (\RuntimeException) {
        }

        $state = $this->index->states()['articles'];
        self::assertNull($state['indexed_at']);
        self::assertSame('нет доступа', $state['error']);
    }

    public function testTitleWordsWeighMoreAndEmptyRecordsAreSkipped(): void
    {
        $this->index->rebuild(new ListSource('articles', [
            new Record('1', 'Доставка ноутбуков', 'Ноутбуки доставляют за день.'),
            new Record('2', 'Пустая запись', '   '),
        ]));

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_fragment'));
        $terms = json_decode((string) $this->db->fetchOne('SELECT terms FROM xdep_rag_fragment'), true);
        self::assertSame(3, $terms['ноутбук'], 'Два раза за название и один за текст');
        self::assertSame(2, $this->index->states()['articles']['records']);
    }

    public function testIndexBuiltWithOtherSynonymsIsReportedAsStale(): void
    {
        $this->index->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));
        self::assertFalse($this->index->states()['articles']['words_changed']);

        $reconfigured = new Index($this->db, new Words([['приема', 'приём']]), $this->clock, 200);
        self::assertTrue($reconfigured->states()['articles']['words_changed'], 'Слова вопроса и слова записей теперь разбираются по-разному');

        $reconfigured->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));
        self::assertFalse($reconfigured->states()['articles']['words_changed']);
    }

    public function testSourcesThatLeftTheProjectAreForgotten(): void
    {
        $this->index->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));
        $this->index->rebuild(new ListSource('old', [new Record('1', 'Старое', 'Текст.')]));

        $this->index->forgetAllExcept(['articles']);

        self::assertSame(['articles'], array_keys($this->index->states()));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_fragment'));
    }

    public function testOtherFragmentSizeIsReportedAsStale(): void
    {
        $this->index->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));
        self::assertFalse($this->index->states()['articles']['words_changed']);

        $resized = new Index($this->db, new Words(), $this->clock, 400);
        self::assertTrue($resized->states()['articles']['words_changed'], 'Фрагменты нарезаны по-другому');

        $resized->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]));
        self::assertFalse($resized->states()['articles']['words_changed']);
    }

    #[DataProvider('badKeys')]
    public function testSourceWithBadKeyIsNotIndexed(string $key): void
    {
        try {
            $this->index->rebuild(new ListSource($key, [new Record('1', 'Доставка', 'Текст.')]));
            self::fail('Источник с таким ключом индексировать нельзя.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('не индексируется', $error->getMessage());
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_fragment'));
        self::assertSame([], $this->index->states());
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'заглавные буквы' => ['Articles'];
        yield 'кириллица' => ['статьи'];
        yield 'дефис' => ['my-articles'];
        yield 'пустой' => [''];
        yield 'длиннее 64' => [str_repeat('a', 65)];
    }

    public function testKeyOfSixtyFourCharactersIsAccepted(): void
    {
        $key = str_repeat('a', 63).'_';
        $this->index->rebuild(new ListSource($key, [new Record('1', 'Доставка', 'Текст.')]));

        self::assertSame([$key], array_keys($this->index->states()));
    }

    public function testRecordIdTooLongFailsRebuildNamingTheRecordAndKeepsOldFragments(): void
    {
        $source = new ListSource('articles', [new Record('1', 'Доставка', 'Курьер привозит технику на дом.')]);
        $this->index->rebuild($source);

        $source->records = [new Record('2', 'Возврат', 'Текст.'), new Record(str_repeat('x', 65), 'Длинный номер', 'Текст.')];
        try {
            $this->index->rebuild($source);
            self::fail('Слишком длинный номер записи должен остановить пересборку.');
        } catch (\LengthException $error) {
            self::assertStringContainsString('xxxxxxxxxxxxxxxxxxxx…', $error->getMessage(), 'Названа запись');
            self::assertStringContainsString('запись №2', $error->getMessage());
        }

        self::assertSame(['1'], $this->db->fetchFirstColumn('SELECT record_id FROM xdep_rag_fragment'), 'Прежние фрагменты остались');
        self::assertStringContainsString('длиннее 64', (string) $this->index->states()['articles']['error']);
    }

    public function testRecordIdOfSixtyFourCharactersIsAccepted(): void
    {
        $this->index->rebuild(new ListSource('articles', [new Record(str_repeat('x', 64), 'Доставка', 'Текст.')]));

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_fragment'));
    }

    public function testUrlLongerThanColumnIsStoredAsNull(): void
    {
        $this->index->rebuild(new ListSource('articles', [
            new Record('1', 'Короткая ссылка', 'Текст.', 'https://example.com/'.str_repeat('a', 492)),
            new Record('2', 'Длинная ссылка', 'Текст.', 'https://example.com/'.str_repeat('a', 493)),
        ]));

        $urls = $this->db->fetchAllKeyValue('SELECT record_id, url FROM xdep_rag_fragment ORDER BY record_id');
        self::assertSame(512, mb_strlen((string) $urls['1']));
        self::assertNull($urls['2']);
    }

    public function testValidityIsComparedInTheClockTimezone(): void
    {
        // Часы в поясе UTC+3, запись заведена в UTC: «до 20:00 UTC» — это 23:00 по UTC+3.
        $clock = new MockClock('2026-11-16 22:30:00', '+03:00');
        $index = new Index($this->db, new Words(), $clock, 200);
        $index->rebuild(new ListSource('articles', [new Record(
            '1', 'Акция', 'Скидка на доставку.', null,
            new \DateTimeImmutable('2026-11-16 09:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-11-16 20:00:00', new \DateTimeZone('UTC')),
        )]));

        self::assertSame(['valid_from' => '2026-11-16 12:00:00', 'valid_until' => '2026-11-16 23:00:00'],
            $this->db->fetchAssociative('SELECT valid_from, valid_until FROM xdep_rag_fragment'));
        self::assertCount(1, $index->searchable(), '22:30 по UTC+3 — запись ещё действует');

        $clock->modify('2026-11-16 23:00:00');
        self::assertCount(0, $index->searchable(), 'Ровно в 23:00 по UTC+3 срок вышел');
    }

    public function testRebuildSurvivesRaceOnSourceRow(): void
    {
        $db = TestDatabase::create(['wrapperClass' => RacingConnection::class]);
        $index = new Index($db, new Words(), $this->clock, 200);

        self::assertSame(['records' => 1, 'fragments' => 1], $index->rebuild(new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')])));
        self::assertSame(1, $db->races, 'Гонка была, пересборка её пережила');
        self::assertNull($index->states()['articles']['error']);
    }

    public function testLockTimeoutIsNotWrittenIntoTheLockedRow(): void
    {
        // Строку держит другая пересборка: запись сбоя в неё упёрлась бы в ту же блокировку и удвоила ожидание.
        $source = new ListSource('articles', [new Record('1', 'Доставка', 'Текст.'), new Record('2', 'Возврат', 'Текст.')]);
        $this->index->rebuild($source);
        $source->failure = new LockWaitTimeoutException(
            new class('Lock wait timeout exceeded') extends \Exception implements \Doctrine\DBAL\Driver\Exception {
                public function getSQLState(): ?string
                {
                    return null;
                }
            },
            null,
        );

        $this->expectException(LockWaitTimeoutException::class);
        try {
            $this->index->rebuild($source);
        } finally {
            self::assertNull($this->index->states()['articles']['error'], 'Сбой ожидания блокировки в состояние не пишется');
        }
    }

    public function testRebuildKeepsStateRowAndClearsFailureOnSuccess(): void
    {
        $source = new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]);
        $this->index->rebuild($source);
        $source->failure = new \RuntimeException('сбой');
        $source->records = [new Record('1', 'Доставка', 'Текст.'), new Record('2', 'Возврат', 'Текст.')];
        try {
            $this->index->rebuild($source);
        } catch (\RuntimeException) {
        }
        $source->failure = null;
        $this->index->rebuild($source);

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_source'));
        self::assertNull($this->index->states()['articles']['failed_at']);
        self::assertSame(2, $this->index->states()['articles']['records']);
    }
}

/**
 * Соединение, на котором первая вставка строки источника «проигрывает гонку»: строка уже есть.
 */
final class RacingConnection extends Connection
{
    public int $races = 0;

    public function insert($table, array $data, array $types = []): int|string
    {
        if (Index::SOURCES === $table && 0 === $this->races) {
            ++$this->races;
            parent::insert($table, $data, $types);
        }

        return parent::insert($table, $data, $types);
    }
}
