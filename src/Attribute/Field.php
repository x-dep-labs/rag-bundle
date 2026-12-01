<?php

declare(strict_types=1);

namespace XDep\RagBundle\Attribute;

/**
 * Неперсональное поле источника знаний. Ставится на свойство или на метод без аргументов.
 *
 * Поле без этой пометки не читается: в индекс попадает только то, что разрешено явно.
 * Одно поле может играть две роли, например срок действия и строку текста «Действует до …».
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Field
{
    /** Название записи. Нужно ровно одно. */
    public const string TITLE = 'title';
    /** Часть текста записи. С подписью поле попадает в текст строкой «Подпись: значение». */
    public const string TEXT = 'text';
    /** Адрес страницы записи: по нему человек откроет источник ответа. */
    public const string URL = 'url';
    /** С какого момента запись действует. */
    public const string VALID_FROM = 'valid_from';
    /** До какого момента запись действует. Дата без времени считается включительно. */
    public const string VALID_UNTIL = 'valid_until';
    /** Можно ли по записи отвечать. Ложь — запись не индексируется: черновик, спорная, снятая с показа. */
    public const string PUBLISHED = 'published';

    public function __construct(
        public string $role = self::TEXT,
        public ?string $label = null,
    ) {
    }
}
