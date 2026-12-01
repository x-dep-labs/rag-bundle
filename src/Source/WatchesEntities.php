<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

/**
 * Источник, записи которого собраны из нескольких сущностей Doctrine.
 *
 * Модуль пересобирает такой источник сам, когда через Doctrine сохранена, изменена или удалена
 * любая из названных сущностей, — так же, как источник, размеченный атрибутами. Правки одних
 * связей «многие ко многим» без изменения самой сущности модуль не видит.
 */
interface WatchesEntities extends KnowledgeSource
{
    /**
     * Сущности, от которых зависят записи источника. Учитываются и их наследники.
     *
     * @return list<class-string>
     */
    public function watchedEntities(): array;
}
