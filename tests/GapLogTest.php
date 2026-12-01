<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use XDep\AiBundle\Grounding\Evidence;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\AiBundle\Turn\TurnResult;
use XDep\RagBundle\Gaps\GapLog;
use XDep\RagBundle\Tests\Support\TestDatabase;
use XDep\RagBundle\Text\Words;

final class GapLogTest extends TestCase
{
    private Connection $db;
    private MockClock $clock;
    private GapLog $gaps;

    protected function setUp(): void
    {
        $this->db = TestDatabase::create();
        $this->clock = new MockClock('2026-11-16 12:00:00');
        $this->gaps = new GapLog($this->db, new Words(), $this->clock, 30);
    }

    public function testOnlyQuestionsLeftWithoutAnswerAreKept(): void
    {
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Сколько стоит доставка в другой город?', [new Evidence('articles:4#0', 'Как работает доставка?', 'Текст')]));
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'request', 'Позовите оператора'));
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'grounding_failed', 'Как отменить заказ?'));
        $this->gaps->note(self::turn(TurnResult::ANSWERED, null, 'Что такое гарантийный талон?'));
        $this->gaps->note(self::turn(TurnResult::FAILED, 'timeout', 'Где вы находитесь?'));

        $rows = $this->gaps->frequent(30);

        self::assertCount(1, $rows, 'Просьба позвать человека, сбой поиска и сбой модели — не пробел в базе знаний');
        self::assertSame('Сколько стоит доставка в другой город?', $rows[0]['question']);
        self::assertSame('no_answer', $rows[0]['reason']);
        self::assertSame(1, $rows[0]['found']);
        self::assertSame('Как работает доставка?', $rows[0]['nearest']);
    }

    public function testSameQuestionInOtherWordsIsCountedTogether(): void
    {
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Сколько стоит доставка в другой город?'));
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Какой срок гарантии на ноутбук?'));
        $this->clock->modify('2026-11-16 15:00:00');
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Подскажите, пожалуйста: доставка в другой город сколько стоит'));

        $rows = $this->gaps->frequent(30);

        self::assertSame([2, 1], array_column($rows, 'times'));
        self::assertSame('Подскажите, пожалуйста: доставка в другой город сколько стоит', $rows[0]['question'], 'Показан последний вариант вопроса');
        self::assertSame('2026-11-16 15:00:00', $rows[0]['last_at']);
    }

    public function testOldQuestionsAreErasedAndLongOnesAreCut(): void
    {
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Старый вопрос про доставку холодильника'));
        $this->clock->modify('2026-12-20 12:00:00');
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'conflict', str_repeat('очень длинный вопрос ', 60)));

        $rows = $this->db->fetchAllAssociative('SELECT question FROM xdep_rag_gap');

        self::assertCount(1, $rows, 'Текст вопросов хранится не дольше заданного срока');
        self::assertSame(500, mb_strlen((string) $rows[0]['question']));
        self::assertStringStartsWith('очень длинный вопрос', (string) $rows[0]['question']);
    }

    public function testOpeningTheListErasesExpiredQuestionsWithoutNewNotes(): void
    {
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Старый вопрос про доставку холодильника'));
        $this->clock->modify('2026-12-20 12:00:00');

        self::assertSame([], $this->gaps->frequent(30));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_gap'), 'Вопрос старше срока хранения стёрт при открытии списка');
    }

    public function testQuestionWithinRetentionSurvivesOpeningTheList(): void
    {
        $this->gaps->note(self::turn(TurnResult::HANDOFF, 'no_answer', 'Вопрос про доставку холодильника'));
        $this->clock->modify('2026-12-10 12:00:00');

        self::assertCount(1, $this->gaps->frequent(30));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM xdep_rag_gap'));
    }

    public static function turnFor(string $question): TurnFinished
    {
        return self::turn(TurnResult::HANDOFF, 'no_answer', $question);
    }

    /**
     * @param list<Evidence> $evidence
     */
    private static function turn(string $status, ?string $reason, string $question, array $evidence = []): TurnFinished
    {
        return new TurnFinished(
            new TurnResult('0193-turn', 'consultant', $status, 'текст', 0, $reason, evidence: $evidence),
            $question,
        );
    }
}
