<?php

declare(strict_types=1);

namespace XDep\RagBundle\Index;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Symfony\Component\Clock\ClockInterface;
use XDep\RagBundle\Source\EntityReader;
use XDep\RagBundle\Source\KnowledgeSource;
use XDep\RagBundle\Text\Splitter;
use XDep\RagBundle\Text\Words;

/**
 * Индекс базы знаний: фрагменты записей со словами для поиска, одна таблица.
 *
 * Источник пересобирается целиком и одной транзакцией: поиск видит либо прежние фрагменты, либо новые,
 * пустого индекса посередине не бывает. Если источник прочитать не удалось, прежние фрагменты остаются,
 * а сбой записывается и виден на странице настроек.
 */
final class Index
{
    /** @internal */
    public const string FRAGMENTS = 'xdep_rag_fragment';
    /** @internal */
    public const string SOURCES = 'xdep_rag_source';
    /** Слово из названия записи весит как два слова из текста. */
    private const int TITLE_WEIGHT = 2;
    private const string TIME = 'Y-m-d H:i:s';
    private const string CONTENT_COLUMNS = 'source, record_id, position, title, url, text';
    /** Длины столбцов таблицы фрагментов. */
    private const int ID_LENGTH = 64;
    private const int URL_LENGTH = 512;
    /**
     * Версия формата индекса. Поднимается вручную при каждой правке {@see Words}, {@see Splitter} и весов слов:
     * индекс, собранный прежним кодом, после этого показывается как устаревший.
     */
    private const int FORMAT = 1;

    /**
     * @internal создаётся контейнером
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Words $words,
        private readonly ClockInterface $clock,
        private readonly int $fragmentSize,
    ) {
    }

    /**
     * Пересобрать фрагменты одного источника.
     *
     * Пересборка одного источника идёт под блокировкой его строки в таблице состояния: две одновременные пересборки
     * выполняются по очереди, и последней записывает та, что читала источник позже. Устаревший индекс новый не затрёт.
     *
     * @return array{records: int, fragments: int}
     *
     * @throws \Throwable источник не прочитан или база не приняла запись; прежние фрагменты остались на месте
     */
    public function rebuild(KnowledgeSource $source): array
    {
        $key = $source->key();
        if (null !== ($problem = EntityReader::keyProblem($key))) {
            throw new \InvalidArgumentException(\sprintf('Источник «%s» не индексируется: %s.', $key, $problem));
        }

        try {
            $this->ensureRow($key);

            return $this->db->transactional(fn (): array => $this->replace($source));
        } catch (\Throwable $error) {
            // Если пересборка упала на ожидании блокировки, строка занята другой пересборкой: записать в неё сбой нельзя,
            // а попытка удвоит ожидание. Ошибку увидит вызывающий код, а состояние покажет итог той пересборки.
            if (!$error instanceof RetryableException) {
                $this->noteFailure($key, $error);
            }

            throw $error;
        }
    }

    /**
     * @return array{records: int, fragments: int}
     */
    private function replace(KnowledgeSource $source): array
    {
        $key = $source->key();
        // Первый запрос транзакции: обычное чтение до блокировки зафиксировало бы снимок MySQL до ожидания.
        if (!$this->lockExistingSource($key)) {
            // Источник убрали между созданием строки и блокировкой. Пересборка создаёт её заново.
            $this->db->insert(self::SOURCES, ['source' => $key, 'records' => 0, 'fragments' => 0]);
        }

        $zone = $this->clock->now()->getTimezone();
        $rows = [];
        $records = 0;
        foreach ($source->records() as $record) {
            ++$records;
            if (mb_strlen($record->id) > self::ID_LENGTH) {
                throw new \LengthException(\sprintf('Номер записи «%s…» длиннее %d знаков (запись №%d источника): такой номер в индекс не помещается.', mb_substr($record->id, 0, 20), self::ID_LENGTH, $records));
            }
            $titleWords = $this->words->of($record->title);
            foreach (Splitter::split($record->text, $this->fragmentSize) as $position => $text) {
                $terms = [];
                foreach ($titleWords as $word) {
                    $terms[$word] = ($terms[$word] ?? 0) + self::TITLE_WEIGHT;
                }
                foreach ($this->words->of($text) as $word) {
                    $terms[$word] = ($terms[$word] ?? 0) + 1;
                }
                $rows[] = [
                    'source' => $key,
                    'record_id' => $record->id,
                    'position' => $position,
                    'title' => mb_substr($record->title, 0, 255),
                    'url' => null !== $record->url && mb_strlen($record->url) <= self::URL_LENGTH ? $record->url : null,
                    'text' => $text,
                    'terms' => json_encode($terms, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR),
                    'length' => array_sum($terms),
                    // Сроки сравниваются со временем часов: приводим их к одному поясу.
                    'valid_from' => $record->validFrom?->setTimezone($zone)->format(self::TIME),
                    'valid_until' => $record->validUntil?->setTimezone($zone)->format(self::TIME),
                ];
            }
        }

        $this->db->delete(self::FRAGMENTS, ['source' => $key]);
        foreach ($rows as $row) {
            $this->db->insert(self::FRAGMENTS, $row);
        }
        $this->db->update(self::SOURCES, [
            'indexed_at' => $this->clock->now()->format(self::TIME),
            'records' => $records,
            'fragments' => \count($rows),
            'words' => $this->signature(),
            'error' => null,
            'failed_at' => null,
        ], ['source' => $key]);

        return ['records' => $records, 'fragments' => \count($rows)];
    }

    /**
     * Строка источника в таблице состояния должна быть до блокировки: блокировка несуществующей строки на MySQL
     * даёт взаимные блокировки. Создаёт её сама пересборка, вне транзакции: одновременный соперник мог создать её раньше,
     * тогда повторная вставка тихо не нужна.
     */
    private function ensureRow(string $key): void
    {
        if (false !== $this->db->fetchOne('SELECT source FROM '.self::SOURCES.' WHERE source = :source', ['source' => $key])) {
            return;
        }
        try {
            $this->db->insert(self::SOURCES, ['source' => $key, 'records' => 0, 'fragments' => 0]);
        } catch (UniqueConstraintViolationException) {
            // Строку одновременно создала другая пересборка.
        }
    }

    private function lockExistingSource(string $key): bool
    {
        // SQLite блокирует базу целиком и построчной блокировки не знает.
        if ($this->db->getDatabasePlatform() instanceof SQLitePlatform) {
            return true;
        }

        return false !== $this->db->createQueryBuilder()->select('source')->from(self::SOURCES)
            ->where('source = :source')->setParameter('source', $key)
            ->forUpdate()->fetchOne();
    }

    /**
     * Отпечаток всего, от чего зависит вид индекса: правила разбора слов, размер фрагмента и формат хранения.
     */
    private function signature(): string
    {
        return md5($this->words->signature().'|'.$this->fragmentSize.'|'.self::FORMAT);
    }

    /**
     * Убрать из индекса источники, которых в проекте больше нет.
     *
     * @internal
     *
     * @param list<string> $known ключи действующих источников
     */
    public function forgetAllExcept(array $known): int
    {
        return $this->db->transactional(function () use ($known): int {
            // Как и при пересборке, сначала занимаем строки источников, затем фрагменты.
            $locked = [];
            foreach (array_diff($this->db->fetchFirstColumn('SELECT source FROM '.self::SOURCES.' ORDER BY source'), $known) as $gone) {
                if ($this->lockExistingSource($gone)) {
                    $locked[] = $gone;
                }
            }

            $removed = 0;
            foreach ($locked as $gone) {
                $this->db->delete(self::FRAGMENTS, ['source' => $gone]);
                $removed += (int) $this->db->delete(self::SOURCES, ['source' => $gone]);
            }

            return $removed;
        });
    }

    /**
     * Состояние источников: когда пересобран, сколько записей и фрагментов, не было ли сбоя после этого.
     *
     * @internal
     *
     * @return array<string, array{indexed_at: string|null, records: int, fragments: int, error: string|null, failed_at: string|null, words_changed: bool}>
     */
    public function states(): array
    {
        $states = [];
        foreach ($this->db->fetchAllAssociative('SELECT * FROM '.self::SOURCES.' ORDER BY source') as $row) {
            $states[(string) $row['source']] = [
                'indexed_at' => $row['indexed_at'],
                'records' => (int) $row['records'],
                'fragments' => (int) $row['fragments'],
                'error' => $row['error'],
                'failed_at' => $row['failed_at'],
                // Синонимы, размер фрагмента или правила разбора слов поменяли после сборки: вопрос и записи теперь разбираются по-разному.
                'words_changed' => null !== $row['indexed_at'] && $row['words'] !== $this->signature(),
            ];
        }

        return $states;
    }

    /**
     * Слова всех фрагментов, по которым сейчас можно отвечать. При необходимости вместе со словами читается текст.
     *
     * @internal
     *
     * @param list<string>|null $sources ключи источников; null — все
     *
     * @return list<array{id: int, terms: array<string, int>, length: int, content?: array{source: string, record_id: string, position: int, title: string, url: string|null, text: string}}>
     */
    public function searchable(?array $sources = null, bool $withContent = false): array
    {
        if ([] === $sources) {
            return [];
        }
        $now = $this->clock->now()->format(self::TIME);
        $sql = 'SELECT id, terms, length'.($withContent ? ', '.self::CONTENT_COLUMNS : '').' FROM '.self::FRAGMENTS
            .' WHERE (valid_from IS NULL OR valid_from <= :now) AND (valid_until IS NULL OR valid_until > :now)';
        $params = ['now' => $now];
        $types = [];
        if (null !== $sources) {
            $sql .= ' AND source IN (:sources)';
            $params['sources'] = $sources;
            $types['sources'] = ArrayParameterType::STRING;
        }

        $out = [];
        foreach ($this->db->fetchAllAssociative($sql, $params, $types) as $row) {
            $fragment = ['id' => (int) $row['id'], 'terms' => json_decode((string) $row['terms'], true) ?: [], 'length' => (int) $row['length']];
            if ($withContent) {
                $fragment['content'] = self::content($row);
            }
            $out[] = $fragment;
        }

        return $out;
    }

    /**
     * @internal
     *
     * @param list<int> $ids
     *
     * @return array<int, array{source: string, record_id: string, position: int, title: string, url: string|null, text: string}>
     */
    public function fragments(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $out = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, '.self::CONTENT_COLUMNS.' FROM '.self::FRAGMENTS.' WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $out[(int) $row['id']] = self::content($row);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row строка фрагмента из базы
     *
     * @return array{source: string, record_id: string, position: int, title: string, url: string|null, text: string}
     */
    private static function content(array $row): array
    {
        return [
            'source' => (string) $row['source'], 'record_id' => (string) $row['record_id'], 'position' => (int) $row['position'],
            'title' => (string) $row['title'], 'url' => $row['url'], 'text' => (string) $row['text'],
        ];
    }

    private function noteFailure(string $source, \Throwable $error): void
    {
        try {
            $change = ['error' => mb_substr($error->getMessage(), 0, 500), 'failed_at' => $this->clock->now()->format(self::TIME)];
            if (0 === $this->db->update(self::SOURCES, $change, ['source' => $source])) {
                $this->db->insert(self::SOURCES, $change + ['source' => $source, 'records' => 0, 'fragments' => 0]);
            }
        } catch (\Throwable) {
            // База недоступна — записать сбой некуда. Исходная ошибка уйдёт вызывающему коду.
        }
    }
}
