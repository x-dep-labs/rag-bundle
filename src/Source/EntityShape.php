<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

/**
 * Разметка сущности атрибутами: что из неё читать и можно ли её индексировать.
 *
 * @internal
 */
final readonly class EntityShape
{
    /**
     * @param class-string                                                                 $class
     * @param list<array{role: string, label: string|null, read: \Closure(object): mixed}> $fields
     * @param string|null                                                                  $refusal почему сущность нельзя индексировать
     */
    public function __construct(
        public string $class,
        public string $key,
        public string $label,
        public array $fields,
        public ?string $refusal,
    ) {
    }
}
