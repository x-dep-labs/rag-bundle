<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use XDep\AiBundle\Grounding\GroundingQuery;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\KnowledgeGrounding;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class KnowledgeGroundingTest extends TestCase
{
    private KnowledgeGrounding $grounding;
    private Search $search;
    private ListSource $articles;

    protected function setUp(): void
    {
        $words = new Words();
        $index = new Index(TestDatabase::create(), $words, new MockClock('2026-11-16 12:00:00'), 200);
        $this->articles = new ListSource('articles', [new Record('1', 'Возврат товара', 'Вернуть товар можно в течение 14 дней.', '/help/returns')]);
        $pickupPoints = new ListSource('pickup_points', [new Record('7', 'Пункт выдачи на Парковой', 'Возврат товара принимает пункт выдачи на Парковой.')]);
        $index->rebuild($this->articles);
        $index->rebuild($pickupPoints);

        $this->search = new Search($index, $words);
        $this->grounding = new KnowledgeGrounding($this->search, 4, new Sources([$this->articles, $pickupPoints]));
    }

    public function testFindsEvidenceInAllSourcesAndKeepsTheirOrigin(): void
    {
        $evidence = $this->grounding->find(new GroundingQuery('consultant', 'возврат товара'));

        self::assertCount(2, $evidence);
        self::assertSame(['articles', 'pickup_points'], self::sourcesOf($evidence));
        self::assertSame('/help/returns', array_values(array_filter($evidence, static fn ($e): bool => 'articles' === $e->meta['source']))[0]->url);
        self::assertSame('knowledge', $this->grounding->key());
    }

    public function testSourceServedByToolIsExcludedFromSearch(): void
    {
        $evidence = $this->grounding->find(new GroundingQuery('consultant', 'возврат товара', toolSources: ['pickup_points']));

        self::assertSame(['articles'], self::sourcesOf($evidence), 'Пункты выдачи модель получает инструментом, а не из поиска');
    }

    public function testToolSourceOutsideTheKnowledgeBaseExcludesNothing(): void
    {
        $evidence = $this->grounding->find(new GroundingQuery('consultant', 'возврат товара', toolSources: ['orders']));

        self::assertCount(2, $evidence);
    }

    public function testAllSourcesServedByToolsLeaveNothingToSearch(): void
    {
        self::assertSame([], $this->grounding->find(new GroundingQuery('consultant', 'возврат товара', toolSources: ['articles', 'pickup_points'])));
    }

    public function testRetiredSourcesAreIgnoredBeforeIndexCleanup(): void
    {
        $query = new GroundingQuery('consultant', 'возврат товара');
        $grounding = new KnowledgeGrounding($this->search, 4, new Sources([$this->articles]));
        self::assertSame(['articles'], self::sourcesOf($grounding->find($query)));
        self::assertSame([], (new KnowledgeGrounding($this->search, 4, new Sources([])))->find($query));
    }

    public function testGroundingWithoutRegistryKeepsUnscopedSearchAndRespectsToolExclusions(): void
    {
        $grounding = new KnowledgeGrounding($this->search, 4);
        self::assertSame(['articles', 'pickup_points'], self::sourcesOf($grounding->find(new GroundingQuery('consultant', 'возврат товара'))));
        self::assertSame([], $grounding->find(new GroundingQuery('consultant', 'возврат товара', toolSources: ['pickup_points'])));
    }

    /**
     * @param list<\XDep\AiBundle\Grounding\Evidence> $evidence
     *
     * @return list<string>
     */
    private static function sourcesOf(array $evidence): array
    {
        $sources = array_map(static fn ($e): string => (string) $e->meta['source'], $evidence);
        sort($sources);

        return $sources;
    }
}
