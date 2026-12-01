<?php

declare(strict_types=1);

namespace XDep\RagBundle\Attribute;

/**
 * Сущность — источник знаний: её записи попадают в индекс и в ответы модели.
 *
 * В индекс идут только поля, помеченные {@see Field}. Сущность, у которой есть хотя бы одно поле
 * с пометкой {@see Personal}, не индексируется вовсе.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Knowledge
{
    /**
     * @param string $key   постоянный ключ источника, например «articles»
     * @param string $label название для страницы настроек, например «Статьи»
     */
    public function __construct(
        public string $key,
        public string $label,
    ) {
    }
}
