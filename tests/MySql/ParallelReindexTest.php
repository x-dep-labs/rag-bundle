<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests\MySql;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

/**
 * Одновременные пересборки одного источника идут по очереди: в индексе остаётся ровно одна полная версия,
 * без смеси и без дублей. На SQLite запись одна на базу — поэтому настоящая MySQL и настоящие процессы.
 */
#[Group('mysql')]
final class ParallelReindexTest extends TestCase
{
    private const int PROCESSES = 10;
    private const int RECORDS = 40;

    public function testTenParallelRebuildsLeaveOneCompleteVersion(): void
    {
        TestDatabase::mysql()->close();
        $start = microtime(true) + 1.0;
        $children = [];
        foreach (range(1, self::PROCESSES) as $version) {
            $pid = pcntl_fork();
            if (-1 === $pid) {
                self::fail('Процесс не запустился.');
            }
            if (0 === $pid) {
                exit(self::rebuild($version, $start));
            }
            $children[] = $pid;
        }
        $codes = [];
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $codes[] = pcntl_wexitstatus($status);
        }

        self::assertSame(array_fill(0, self::PROCESSES, 0), $codes, 'Все пересборки завершились: они ждут друг друга, а не падают');
        $db = TestDatabase::mysqlConnection();
        $versions = $db->fetchFirstColumn("SELECT DISTINCT SUBSTRING_INDEX(record_id, '-', 1) FROM xdep_rag_fragment WHERE source = 'articles'");
        self::assertCount(1, $versions, 'Фрагменты одной версии источника, без смеси');
        self::assertSame(self::RECORDS, (int) $db->fetchOne("SELECT COUNT(DISTINCT record_id) FROM xdep_rag_fragment WHERE source = 'articles'"));
        self::assertSame(self::RECORDS, (int) $db->fetchOne("SELECT records FROM xdep_rag_source WHERE source = 'articles'"));

        $words = new Words();
        $hits = (new Search(new Index($db, $words, new NativeClock(), 200), $words))->find('гарантийный ремонт ноутбука');
        self::assertNotSame([], $hits, 'Поиск на MySQL находит фрагменты');
    }

    /** Код выхода: 0 — пересборка прошла, 1 — упала. */
    private static function rebuild(int $version, float $start): int
    {
        try {
            $records = [];
            foreach (range(1, self::RECORDS) as $n) {
                $records[] = new Record("v{$version}-{$n}", "Статья {$n}", str_repeat("Гарантийный ремонт ноутбука, версия {$version}. ", 20));
            }
            $words = new Words();
            $index = new Index(TestDatabase::mysqlConnection(), $words, new NativeClock(), 200);
            time_sleep_until($start);
            $index->rebuild(new ListSource('articles', $records));

            return 0;
        } catch (\Throwable) {
            return 1;
        }
    }
}
