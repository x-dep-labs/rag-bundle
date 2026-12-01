<?php

declare(strict_types=1);

namespace XDep\RagBundle\Gaps;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\RagBundle\Text\Words;

/**
 * Вопросы, на которые в базе знаний не нашлось ответа. По ним видно, чего в базе не хватает.
 *
 * Это единственное место модуля, где хранится текст, написанный человеком. Хранится ограниченное число дней;
 * старые строки стираются при новой записи или явной очистке. Отчёт сам таблицу не меняет.
 */
final class GapLog
{
    public const string TABLE = 'xdep_rag_gap';
    /** С этими причинами вопрос остался без ответа по существу. Просьба позвать человека сюда не относится. */
    public const array REASONS = ['no_answer', 'conflict', 'ungrounded', 'bad_verdict'];
    public const int PAGE_SIZE = 50;
    public const int EXAMPLE_LIMIT = 10;
    private const int TEXT_LIMIT = 500;
    private const string TIME = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $db,
        private readonly Words $words,
        private readonly ClockInterface $clock,
        private readonly int $retentionDays,
    ) {
    }

    /**
     * Подписчик на окончание хода.
     */
    public function note(TurnFinished $event): void
    {
        $result = $event->result;
        if (TurnResult::HANDOFF !== $result->status || !\in_array($result->reason, self::REASONS, true)) {
            return;
        }
        $now = $this->clock->now();
        // Один и тот же вопрос, заданный разными словоформами и в другом порядке, считается одним.
        $words = array_values(array_unique($this->words->of($event->userText)));
        sort($words);

        $this->db->insert(self::TABLE, [
            'created_at' => $now->format(self::TIME),
            'skill' => $result->skill,
            'turn_id' => $result->turnId,
            'reason' => $result->reason,
            'question' => mb_substr(trim($event->userText), 0, self::TEXT_LIMIT),
            'signature' => md5(implode(' ', $words)),
            'found' => \count($result->evidence),
            'nearest' => isset($result->evidence[0]) ? mb_substr($result->evidence[0]->title, 0, 255) : null,
        ]);
        $this->removeExpired();
    }

    /**
     * Вопросы без ответа за последние дни, от самых частых.
     *
     * @return list<array{question: string, times: int, last_at: string, reason: string, found: int, nearest: string|null}>
     */
    public function frequent(int $days, int $limit = 50): array
    {
        // Сохраняем прежний порядок обслуживания для внутренних вызовов. Страница читает report().
        $this->removeExpired();

        return array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['question', 'times', 'last_at', 'reason', 'found', 'nearest'])),
            $this->report($days, limit: max(1, $limit))['rows']);
    }

    /**
     * Группы за период, их объём и последние примеры выбранной группы. Только чтение.
     *
     * @return array{rows: list<array{question: string, times: int, last_at: string, reason: string, found: int, nearest: string|null, signature: string, skill: string, turn_id: string}>, cases: int, groups: int, through: int|null, more: bool, examples: array<int, array<string, mixed>>, example_count: int, expired: int}
     */
    public function report(int $days, string $skill = '', string $reason = '', int $page = 1, ?int $through = null, string $signature = '', int $limit = self::PAGE_SIZE): array
    {
        $now = $this->clock->now();
        $scope = $this->db->createQueryBuilder()->from(self::TABLE, 'g')->where('g.created_at >= :since')
            ->setParameter('since', $now->modify(\sprintf('-%d days', min(max(1, $days), $this->retentionDays)))->format(self::TIME));
        if ('' !== $skill) {
            $scope->andWhere('g.skill = :skill')->setParameter('skill', $skill);
        }
        if ('' !== $reason) {
            $scope->andWhere('g.reason = :reason')->setParameter('reason', $reason);
        }
        if (null !== $through) {
            $scope->andWhere('g.id <= :through')->setParameter('through', $through);
        }
        $totals = (clone $scope)->select('COUNT(*) AS case_count', 'COUNT(DISTINCT g.signature) AS group_count', 'MAX(g.id) AS last_id')->fetchAssociative();
        $head = (int) ($totals['last_id'] ?? 0);
        if (null === $through) {
            $scope->andWhere('g.id <= :through')->setParameter('through', $head);
        }
        $groups = (clone $scope)->select('g.signature', 'MAX(g.id) AS last_id', 'COUNT(*) AS times')
            ->groupBy('g.signature')->orderBy('times', 'DESC')->addOrderBy('last_id', 'DESC')
            ->setFirstResult(($page - 1) * $limit)->setMaxResults($limit + 1)->fetchAllAssociative();
        $rows = [] === $groups ? [] : $this->db->fetchAllAssociativeIndexed(
            'SELECT id, question, created_at, reason, found, nearest, skill, turn_id FROM '.self::TABLE.' WHERE id IN (:ids)',
            ['ids' => array_map(static fn (array $g): int => (int) $g['last_id'], \array_slice($groups, 0, $limit))],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $out = [];
        foreach ($groups as $group) {
            $row = $rows[(int) $group['last_id']] ?? null;
            if (null !== $row) {
                $out[] = [
                    'question' => (string) $row['question'], 'times' => (int) $group['times'], 'last_at' => (string) $row['created_at'],
                    'reason' => (string) $row['reason'], 'found' => (int) $row['found'], 'nearest' => null === $row['nearest'] ? null : (string) $row['nearest'],
                    'signature' => (string) $group['signature'], 'skill' => (string) $row['skill'], 'turn_id' => (string) $row['turn_id'],
                ];
            }
        }
        $examples = [];
        $exampleCount = 0;
        if ('' !== $signature) {
            $exampleScope = (clone $scope)->andWhere('g.signature = :signature')->setParameter('signature', $signature);
            $exampleCount = (int) (clone $exampleScope)->select('COUNT(*)')->fetchOne();
            $examples = $exampleScope->select('g.question', 'g.created_at', 'g.reason', 'g.skill', 'g.turn_id', 'g.found', 'g.nearest')
                ->orderBy('g.id', 'DESC')->setMaxResults(self::EXAMPLE_LIMIT)->fetchAllAssociative();
        }

        return [
            'rows' => $out, 'cases' => (int) ($totals['case_count'] ?? 0), 'groups' => (int) ($totals['group_count'] ?? 0),
            'through' => $through ?? ($head ?: null), 'more' => \count($groups) > $limit,
            'examples' => $examples, 'example_count' => $exampleCount,
            'expired' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::TABLE.' WHERE created_at < :cutoff', ['cutoff' => $this->cutoff($now)]),
        ];
    }

    /**
     * Стереть вопросы старше срока хранения.
     */
    public function removeExpired(): int
    {
        return (int) $this->db->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE created_at < :cutoff',
            ['cutoff' => $this->cutoff($this->clock->now())],
        );
    }

    private function cutoff(\DateTimeImmutable $now): string
    {
        return $now->modify(\sprintf('-%d days', $this->retentionDays))->format(self::TIME);
    }

    public function retentionDays(): int
    {
        return $this->retentionDays;
    }
}
