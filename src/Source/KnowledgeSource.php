<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

/**
 * Источник знаний. Сущности Doctrine подключаются атрибутами, а всё остальное — файлы, чужой API,
 * выгрузка из учётной системы — этим интерфейсом.
 */
interface KnowledgeSource
{
    /**
     * Постоянный ключ источника, например «articles».
     */
    public function key(): string;

    /**
     * Название для страницы настроек.
     */
    public function label(): string;

    /**
     * Все записи, по которым сейчас можно отвечать. Черновики и спорные записи источник не отдаёт.
     *
     * @return iterable<Record>
     */
    public function records(): iterable;
}
