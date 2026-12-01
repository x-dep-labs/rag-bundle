<?php

declare(strict_types=1);

namespace XDep\RagBundle\Search;

/**
 * Найденный фрагмент базы знаний.
 */
final readonly class Hit
{
    /**
     * @param string       $ref     постоянный адрес фрагмента: «источник:запись#номер»
     * @param list<string> $matched слова вопроса, которые нашлись во фрагменте
     */
    public function __construct(
        public string $ref,
        public string $source,
        public string $recordId,
        public string $title,
        public string $text,
        public ?string $url,
        public float $score,
        public array $matched,
    ) {
    }
}
