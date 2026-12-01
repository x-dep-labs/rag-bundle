<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use XDep\RagBundle\Doctrine\ReindexOnChange;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Source\WatchesEntities;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class ReindexOnChangeTest extends TestCase
{
    private EntityManager $em;
    private WatchingSource $source;
    private Index $index;
    private ReindexLog $log;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfig([], true);
        $config->enableNativeLazyObjects(true);
        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($this->em))->createSchema(array_map($this->em->getClassMetadata(...), [Shop::class, Kiosk::class, Unrelated::class]));

        $this->source = new WatchingSource('shops', [Shop::class]);
        $this->index = new Index(TestDatabase::create(), new Words(), new MockClock('2026-11-16 12:00:00'), 200);
        $this->log = new ReindexLog();
        $listener = new ReindexOnChange(new Sources([$this->source]), $this->index, $this->log);
        $this->em->getEventManager()->addEventListener(['onFlush', 'postFlush'], $listener);
    }

    public function testWatchedEntitiesRebuildSourceExactlyOncePerFlush(): void
    {
        $this->em->persist(new Shop());
        $this->em->persist(new Shop());
        $this->em->persist(new Shop());
        $this->em->flush();
        self::assertSame(1, $this->source->reads, 'Три записи за один flush — одна пересборка');

        $this->em->flush();
        self::assertSame(1, $this->source->reads, 'Пустой flush ничего не пересобирает');

        $this->em->persist(new Shop());
        $this->em->flush();
        self::assertSame(2, $this->source->reads);
        self::assertSame('shops', array_key_first($this->index->states()));
    }

    public function testUpdateAndDeleteRebuildToo(): void
    {
        $shop = new Shop();
        $this->em->persist($shop);
        $this->em->flush();

        $shop->name = 'Другое имя';
        $this->em->flush();
        self::assertSame(2, $this->source->reads);

        $this->em->remove($shop);
        $this->em->flush();
        self::assertSame(3, $this->source->reads);
    }

    public function testSubclassOfWatchedEntityCountsAndUnrelatedDoesNot(): void
    {
        $this->em->persist(new Kiosk());
        $this->em->flush();
        self::assertSame(1, $this->source->reads, 'Наследник наблюдаемой сущности тоже следит');

        $this->em->persist(new Unrelated());
        $this->em->flush();
        self::assertSame(1, $this->source->reads, 'Чужая сущность источник не трогает');
    }

    public function testIndexFailureDoesNotBreakFlush(): void
    {
        $this->source->failure = new \RuntimeException('учётная система не отвечает');
        $shop = new Shop();
        $this->em->persist($shop);
        $this->em->flush();

        self::assertNotNull($shop->id, 'Запись сохранена');
        self::assertCount(1, $this->log->errors);
        self::assertStringContainsString('учётная система не отвечает', $this->log->errors[0]);
        self::assertSame('учётная система не отвечает', $this->index->states()['shops']['error'], 'Сбой виден на странице настроек');
    }
}

final class ReindexLog extends AbstractLogger
{
    /** @var list<string> */
    public array $errors = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ('error' === $level) {
            $this->errors[] = strtr((string) $message, ['{source}' => (string) ($context['source'] ?? ''), '{message}' => (string) ($context['message'] ?? '')]);
        }
    }
}

final class WatchingSource implements WatchesEntities
{
    public int $reads = 0;
    public ?\Throwable $failure = null;

    /** @param list<class-string> $watched */
    public function __construct(private readonly string $key, private readonly array $watched)
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Магазины';
    }

    public function watchedEntities(): array
    {
        return $this->watched;
    }

    public function records(): iterable
    {
        ++$this->reads;
        if (null !== $this->failure) {
            throw $this->failure;
        }
        yield new Record('1', 'Магазин', 'Адрес магазина.');
    }
}

#[ORM\Entity]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: 'kind', type: 'string')]
#[ORM\DiscriminatorMap(['shop' => Shop::class, 'kiosk' => Kiosk::class])]
class Shop
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\Column]
    public string $name = 'Магазин';
}

#[ORM\Entity]
class Kiosk extends Shop
{
}

#[ORM\Entity]
class Unrelated
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
}
