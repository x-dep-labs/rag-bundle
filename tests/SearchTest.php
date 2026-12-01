<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\Hit;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Tests\Support\ListSource;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class SearchTest extends TestCase
{
    private Connection $db;
    private MockClock $clock;
    private Index $index;
    private Search $search;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->clock = new MockClock('2026-11-16 12:00:00');
        $words = new Words([['приема', 'приём', 'прием'], ['потерять', 'потерял', 'потеряю', 'утеря', 'утерян']]);
        $this->index = new Index($this->db, $words, $this->clock, 600);
        $this->search = new Search($this->index, $words);

        $this->index->rebuild(new ListSource('articles', [
            new Record('1', 'Как изменить заказ?', 'Изменить заказ можно в любом пункте выдачи или в личном кабинете. Разницу в цене пересчитают на день обращения.', '/articles/1'),
            new Record('2', 'Что такое гарантийный талон?', 'Гарантийный талон — документ, который магазин прикладывает к покупке. В нём указаны модель и срок гарантии.'),
            new Record('3', 'Что делать, если гарантийный талон утерян?', 'Обратитесь в пункт выдачи с чеком: дубликат оформят в день обращения.'),
            new Record('4', 'Какие товары можно вернуть?', 'Вернуть можно технику, аксессуары и игрушки в заводской упаковке.'),
        ]));
        $this->index->rebuild(new ListSource('promotions', [
            new Record('1', 'Акция «Осенняя»', 'Скидка для новых покупателей.', null, new \DateTimeImmutable('2026-11-01'), new \DateTimeImmutable('2026-11-30')),
            new Record('2', 'Акция «Летняя»', 'Скидка на аксессуары.', null, new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-09-01')),
            new Record('3', 'Акция «Новогодняя»', 'Скидка в праздники.', null, new \DateTimeImmutable('2026-12-20'), null),
        ]));
    }

    public function testFindsRecordByWordsInAnyForm(): void
    {
        $hits = $this->search->find('Подскажите, как мне оформить изменение заказа?');

        self::assertSame('articles:1#0', $hits[0]->ref);
        self::assertSame('Как изменить заказ?', $hits[0]->title);
        self::assertSame('/articles/1', $hits[0]->url);
        self::assertContains('заказ', $hits[0]->matched, 'Синоним из настроек свёл «заказа» и «заказ» к одному слову');
        self::assertGreaterThan(0, $hits[0]->score);
    }

    public function testRelatedWordIsFoundByCommonBeginning(): void
    {
        // «изменяю» и «изменить» дают разные основы, но одно начало.
        self::assertSame('articles:1#0', $this->search->find('изменяю')[0]->ref);
    }

    public function testFollowUpQuestionIsUnderstoodFromEarlierMessages(): void
    {
        self::assertSame([], self::refs($this->search->find('А если его нет?')));

        // У уточнения есть своё слово из базы знаний: оно выбирает запись, прежнее сообщение её только поднимает.
        self::assertSame(['articles:3#0'], self::refs($this->search->find('А если я его потеряю?', ['Что такое гарантийный талон?'])));

        // Своих слов из базы знаний у уточнения нет — тема берётся из прежнего сообщения.
        $hits = $this->search->find('А это надолго?', ['Что такое гарантийный талон?']);
        self::assertSame('articles:2#0', $hits[0]->ref);
    }

    public function testEarlierTopicDoesNotLeakIntoNewQuestion(): void
    {
        $refs = self::refs($this->search->find('Какие товары можно вернуть?', ['Что делать, если гарантийный талон утерян?', 'Как изменить заказ?']));

        self::assertSame('articles:4#0', $refs[0]);
        self::assertNotContains('articles:3#0', $refs, 'Запись прежней темы без единого слова нового вопроса в выдачу не идёт');
        self::assertNotContains('articles:1#0', $refs);
    }

    public function testEarlierMessagesRaiseRecordsCloserToTheConversation(): void
    {
        // Слова «пункт выдачи» есть в двух записях; после разговора об изменении заказа выше та, что о нём.
        $plain = self::refs($this->search->find('это делают в пункте выдачи?'));
        $inContext = self::refs($this->search->find('это делают в пункте выдачи?', ['Как изменить заказ?']));

        self::assertContains('articles:1#0', $plain);
        self::assertContains('articles:3#0', $plain);
        self::assertSame('articles:1#0', $inContext[0]);
    }

    public function testNothingInCommonMeansNothingFound(): void
    {
        self::assertSame([], $this->search->find('Кто выиграл чемпионат мира по футболу?'));
        self::assertSame([], $this->search->find('Здравствуйте!'));
        self::assertSame([], $this->search->find(''));
    }

    public function testExpiredAndFutureRecordsAreIgnoredWithoutReindexing(): void
    {
        self::assertSame(['promotions:1#0'], self::refs($this->search->find('акция скидка')), 'Летняя кончилась, новогодняя не началась');

        $this->clock->modify('2026-12-25 12:00:00');
        self::assertSame(['promotions:3#0'], self::refs($this->search->find('акция скидка')), 'Срок проверяется в момент вопроса');
    }

    public function testMuchWeakerFragmentsDoNotReachTheModel(): void
    {
        $refs = self::refs($this->search->find('утерян гарантийный талон дубликат чек'));

        self::assertSame('articles:3#0', $refs[0]);
        self::assertNotContains('articles:1#0', $refs, 'Запись, совпавшая одним общим словом, только зашумила бы ответ');
    }

    public function testLimitAndSourceFilter(): void
    {
        self::assertCount(1, $this->search->find('гарантийный талон', [], 1));
        self::assertSame(['promotions:1#0'], self::refs($this->search->find('скидка на аксессуары', [], 4, ['promotions'])));
    }

    public function testSearchReturnsConsistentHitDuringRebuild(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'rag-search-');
        self::assertIsString($path);
        $writer = null;
        $reader = null;
        try {
            $writer = TestDatabase::create(['path' => $path]);
            $reader = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path, 'wrapperClass' => SearchReadBarrier::class]);
            self::assertInstanceOf(SearchReadBarrier::class, $reader);
            $words = new Words();
            $index = new Index($writer, $words, $this->clock, 600);
            $search = new Search(new Index($reader, $words, $this->clock, 600), $words);
            $source = new ListSource('faq', [new Record('1', 'Где выдают заказы?', 'Заказы выдают у синей стойки.')]);
            $index->rebuild($source);
            $reader->afterTerms = static function () use ($index, $source): void {
                $source->records = [new Record('1', 'Где выдают заказы?', 'Заказы выдают у красной стойки.')];
                $index->rebuild($source);
            };

            $hits = $search->find('Где выдают заказы?', sources: ['faq']);

            self::assertNull($reader->afterTerms, 'Барьер пересборки должен сработать');
            self::assertSame(['faq:1#0'], self::refs($hits));
            self::assertContains($hits[0]->text, ['Заказы выдают у синей стойки.', 'Заказы выдают у красной стойки.']);
            self::assertSame('Заказы выдают у красной стойки.', $search->find('Где выдают заказы?', sources: ['faq'])[0]->text);
        } finally {
            $reader?->close();
            $writer?->close();
            unlink($path);
        }
    }

    /**
     * @param list<Hit> $hits
     *
     * @return list<string>
     */
    private static function refs(array $hits): array
    {
        return array_map(static fn (Hit $hit): string => $hit->ref, $hits);
    }
}

final class SearchReadBarrier extends Connection
{
    public ?\Closure $afterTerms = null;

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        if (null !== $this->afterTerms && str_starts_with($query, 'SELECT id, terms, length')) {
            $rebuild = $this->afterTerms;
            $this->afterTerms = null;
            $rebuild();
        }

        return $rows;
    }
}
