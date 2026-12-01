<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

/**
 * Одна запись источника знаний в том виде, в каком она идёт в индекс. Персональных данных здесь быть не должно.
 *
 * Сроки действия. Момент приводится к часовому поясу приложения (часов модуля) при сборке индекса, поэтому
 * запись можно заводить в любом поясе. Срок «с» включает границу, срок «до» её не включает: ровно в этот момент
 * запись уже не действует. Срок, заданный датой без времени («до 30 ноября»), считается включительно, в поясе
 * приложения: источник передаёт в «до» начало следующего дня. Источники на атрибутах делают это сами.
 */
final readonly class Record
{
    /**
     * @param string                  $id         номер записи внутри источника
     * @param \DateTimeImmutable|null $validUntil момент, с которого запись перестаёт действовать
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $text,
        public ?string $url = null,
        public ?\DateTimeImmutable $validFrom = null,
        public ?\DateTimeImmutable $validUntil = null,
    ) {
    }
}
