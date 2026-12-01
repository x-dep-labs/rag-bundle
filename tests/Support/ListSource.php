<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests\Support;

use XDep\RagBundle\Source\KnowledgeSource;
use XDep\RagBundle\Source\Record;

/**
 * Источник знаний для тестов: отдаёт заданные записи или падает при чтении.
 */
final class ListSource implements KnowledgeSource
{
    /**
     * @param list<Record> $records
     */
    public function __construct(
        private readonly string $key,
        public array $records,
        public ?\Throwable $failure = null,
    ) {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return 'Тестовый источник';
    }

    public function records(): iterable
    {
        foreach ($this->records as $i => $record) {
            if (null !== $this->failure && $i > 0) {
                // Источник падает посередине чтения: часть записей уже отдана.
                throw $this->failure;
            }
            yield $record;
        }
        if (null !== $this->failure && [] === $this->records) {
            throw $this->failure;
        }
    }
}
