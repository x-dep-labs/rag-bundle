<?php

declare(strict_types=1);

namespace XDep\RagBundle\Search;

use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Grounding\GroundingProvider;
use XDep\AiBundle\Grounding\GroundingQuery;
use XDep\RagBundle\Source\Sources;

/**
 * База знаний как поставщик сведений для хода. Навык подключает её настройкой «grounding: [knowledge]».
 */
final class KnowledgeGrounding implements GroundingProvider
{
    public const string KEY = 'knowledge';

    public function __construct(
        private readonly Search $search,
        private readonly int $limit,
        private readonly ?Sources $sources = null,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function stage(): string
    {
        return 'Ищу в базе знаний';
    }

    public function find(GroundingQuery $query): array
    {
        $included = null;
        if (null !== $this->sources || [] !== $query->toolSources) {
            $keys = array_map('strval', array_keys($this->sources?->all() ?? []));
            $included = array_values(array_diff($keys, $query->toolSources));
        }

        return array_map(
            static fn (Hit $hit): Evidence => new Evidence($hit->ref, $hit->title, $hit->text, $hit->url, [
                'source' => $hit->source, 'record' => $hit->recordId, 'score' => $hit->score, 'matched' => $hit->matched,
            ]),
            $this->search->find($query->text, $query->previous, $this->limit, $included),
        );
    }
}
