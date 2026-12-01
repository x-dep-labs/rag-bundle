<?php

declare(strict_types=1);

namespace XDep\RagBundle\Search;

use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Text\Words;

/**
 * Поиск по словам. Фрагменты ранжируются в памяти формулой BM25: редкое слово вопроса весит больше частого,
 * длинный фрагмент не выигрывает только за счёт длины.
 *
 * Поискового движка нет намеренно: на базе в сотни и тысячи фрагментов чтение таблицы и счёт
 * в памяти занимают миллисекунды и одинаково работают на любой базе данных.
 */
final class Search
{
    private const float K1 = 1.2;
    private const float B = 0.75;
    /** Родственное слово весит меньше точного совпадения. */
    private const float KIN_WEIGHT = 0.7;
    /** Слова из прежних сообщений человека только подсказывают тему уточняющего вопроса. */
    private const float PREVIOUS_WEIGHT = 0.4;
    /** Фрагмент заметно слабее лучшего в выдачу не идёт: он только зашумит ответ. */
    private const float FLOOR = 0.3;

    /**
     * @internal создаётся контейнером
     */
    public function __construct(
        private readonly Index $index,
        private readonly Words $words,
    ) {
    }

    /**
     * @param list<string>      $previous прежние сообщения человека, от последнего
     * @param list<string>|null $sources  в каких источниках искать; null — во всех
     *
     * @return list<Hit> от самого подходящего; пусто — ничего не найдено
     */
    public function find(string $text, array $previous = [], int $limit = 4, ?array $sources = null): array
    {
        $own = array_fill_keys($this->words->of($text), 1.0);
        $hint = [];
        foreach ($previous as $earlier) {
            $hint += array_fill_keys($this->words->of($earlier), self::PREVIOUS_WEIGHT);
        }
        $hint = array_diff_key($hint, $own);

        // Обычно текст читается только для лучших фрагментов. Если пересборка успела заменить
        // один из них, повторяем поиск по словам и текстам из одного запроса к индексу.
        foreach ([false, true] as $withContent) {
            $fragments = $this->index->searchable($sources, $withContent);
            if ([] === $fragments) {
                return [];
            }
            // Запись должна совпасть хотя бы с одним словом вопроса. Прежние сообщения только поднимают
            // те записи, что ближе к теме разговора: иначе прошлая тема подмешивалась бы в каждый новый вопрос.
            $hits = $this->rank($fragments, $own, $hint, $limit);
            if ([] === $hits && isset($previous[0])) {
                // Своих слов не нашлось — это уточнение вроде «а это платно?»: ищем по прежнему сообщению.
                $hits = $this->rank($fragments, array_fill_keys($this->words->of($previous[0]), 1.0), [], $limit);
            }
            if (null !== $hits) {
                return $hits;
            }
        }

        return [];
    }

    /**
     * @param list<array{id: int, terms: array<string, int>, length: int, content?: array{source: string, record_id: string, position: int, title: string, url: string|null, text: string}}> $fragments
     * @param array<string, float>                                                                                                                                                           $required  слова, хотя бы одно из которых должно быть во фрагменте
     * @param array<string, float>                                                                                                                                                           $boost     слова, которые только добавляют вес
     *
     * @return list<Hit>|null null — пересборка заменила фрагмент, найденный по словам
     */
    private function rank(array $fragments, array $required, array $boost, int $limit): ?array
    {
        if ([] === $required) {
            return [];
        }
        $wanted = $required + $boost;

        // Какие слова индекса отвечают каждому слову вопроса: оно само и родственные по общему началу.
        $vocabulary = [];
        $total = 0;
        foreach ($fragments as $fragment) {
            $vocabulary += $fragment['terms'];
            $total += $fragment['length'];
        }
        $kin = [];
        foreach (array_keys($wanted) as $word) {
            $word = (string) $word;
            $kin[$word] = isset($vocabulary[$word]) ? [$word => 1.0] : [];
            if (mb_strlen($word) < Words::KIN_FROM) {
                continue;
            }
            foreach ($vocabulary as $known => $_) {
                $known = (string) $known;
                if ($known !== $word && mb_strlen($known) >= Words::KIN_FROM && (str_starts_with($known, $word) || str_starts_with($word, $known))) {
                    $kin[$word][$known] = self::KIN_WEIGHT;
                }
            }
        }

        // Сколько раз слово вопроса встретилось в каждом фрагменте и в скольких фрагментах оно есть вообще.
        $found = [];
        $spread = [];
        foreach ($fragments as $i => $fragment) {
            foreach ($kin as $word => $forms) {
                $times = 0.0;
                foreach ($forms as $form => $weight) {
                    $times += ($fragment['terms'][$form] ?? 0) * $weight;
                }
                if ($times > 0) {
                    $found[$i][$word] = $times;
                    $spread[$word] = ($spread[$word] ?? 0) + 1;
                }
            }
        }

        $count = \count($fragments);
        $average = max(1.0, $total / $count);
        $scores = [];
        foreach ($found as $i => $words) {
            if ([] === array_intersect_key($words, $required)) {
                continue;
            }
            $score = 0.0;
            foreach ($words as $word => $times) {
                $rarity = log(1 + ($count - $spread[$word] + 0.5) / ($spread[$word] + 0.5));
                $score += $wanted[$word] * $rarity * $times * (self::K1 + 1)
                    / ($times + self::K1 * (1 - self::B + self::B * $fragments[$i]['length'] / $average));
            }
            $scores[$i] = $score;
        }
        if ([] === $scores) {
            return [];
        }
        arsort($scores);
        $best = reset($scores);
        $top = \array_slice(array_filter($scores, static fn (float $score): bool => $score >= $best * self::FLOOR), 0, $limit, true);

        $rows = isset($fragments[0]['content'])
            ? []
            : $this->index->fragments(array_map(static fn (int $i): int => $fragments[$i]['id'], array_keys($top)));
        $hits = [];
        foreach ($top as $i => $score) {
            $fragment = $fragments[$i];
            $row = $fragment['content'] ?? $rows[$fragment['id']] ?? null;
            if (null === $row) {
                return null;
            }
            $hits[] = new Hit(
                \sprintf('%s:%s#%d', $row['source'], $row['record_id'], $row['position']),
                $row['source'], $row['record_id'], $row['title'], $row['text'], $row['url'],
                round($score, 3), array_map('strval', array_keys($found[$i])),
            );
        }

        return $hits;
    }
}
