<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Все источники знаний проекта: объявленные интерфейсом и сущности, размеченные атрибутами.
 */
final class Sources
{
    /** @var array<string, KnowledgeSource>|null */
    private ?array $all = null;
    /** @var array<class-string, string> */
    private array $refused = [];
    /** @var array<string, list<class-string>>|null */
    private ?array $watchers = null;

    /**
     * @param iterable<KnowledgeSource> $declared
     */
    public function __construct(
        private readonly iterable $declared,
        private readonly ?ManagerRegistry $doctrine = null,
    ) {
    }

    /**
     * @return array<string, KnowledgeSource>
     */
    public function all(): array
    {
        if (null !== $this->all) {
            return $this->all;
        }
        $all = [];
        foreach ($this->declared as $source) {
            if (null !== ($problem = EntityReader::keyProblem($source->key()))) {
                $this->refused[$source::class] = \sprintf('ключ «%s»: %s', $source->key(), $problem);
                continue;
            }
            $all[$source->key()] = $source;
        }
        foreach ($this->doctrine?->getManagers() ?? [] as $em) {
            // Записи сущностей читает только Doctrine ORM; другие менеджеры объектов источников не дают.
            if (!$em instanceof EntityManagerInterface) {
                continue;
            }
            foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
                $shape = EntityReader::shape($metadata->getName());
                if (null === $shape) {
                    continue;
                }
                if (null !== $shape->refusal) {
                    $this->refused[$shape->class] = $shape->refusal;
                } elseif (isset($all[$shape->key])) {
                    $this->refused[$shape->class] = \sprintf('ключ «%s» уже занят другим источником', $shape->key);
                } else {
                    $all[$shape->key] = new EntitySource($shape, $em);
                }
            }
        }

        // Порядок не должен зависеть от того, в какой очерёдности Doctrine отдал сущности.
        ksort($all);

        return $this->all = $all;
    }

    public function get(string $key): ?KnowledgeSource
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Сущности, которые объявлены источником знаний, но в индекс не идут, и почему.
     *
     * @return array<class-string, string>
     */
    public function refused(): array
    {
        $this->all();

        return $this->refused;
    }

    /**
     * Ключи источников, которым нужна пересборка после правки сущности: сама размеченная сущность
     * и источники, объявившие её через {@see WatchesEntities}.
     *
     * @param class-string $class
     *
     * @return list<string>
     */
    public function keysAffectedBy(string $class): array
    {
        $keys = [];
        $shape = EntityReader::shape($class);
        if (null !== $shape && null === $shape->refusal) {
            $keys[] = $shape->key;
        }
        foreach ($this->watchers() as $key => $watched) {
            foreach ($watched as $parent) {
                if (is_a($class, $parent, true)) {
                    $keys[] = $key;
                    break;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<string, list<class-string>> ключ источника → сущности, за которыми он следит
     */
    private function watchers(): array
    {
        if (null === $this->watchers) {
            $this->watchers = [];
            foreach ($this->declared as $source) {
                if ($source instanceof WatchesEntities) {
                    $this->watchers[$source->key()] = $source->watchedEntities();
                }
            }
        }

        return $this->watchers;
    }
}
