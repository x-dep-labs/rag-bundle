<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\RagBundle\Text\Splitter;

final class SplitterTest extends TestCase
{
    public function testShortTextIsOneFragment(): void
    {
        self::assertSame(["Первый абзац.\nВторой абзац."], Splitter::split("Первый абзац.\n\nВторой абзац.", 600));
        self::assertSame([], Splitter::split("  \n ", 600));
    }

    public function testLongTextIsCutByParagraphsThenSentences(): void
    {
        $first = str_repeat('Первое предложение абзаца. ', 4);
        $second = str_repeat('Второе предложение другого абзаца. ', 4);

        $fragments = Splitter::split($first."\n\n".$second, 120);

        self::assertGreaterThan(2, \count($fragments));
        foreach ($fragments as $fragment) {
            self::assertLessThanOrEqual(120, mb_strlen($fragment));
            self::assertMatchesRegularExpression('/\.$/u', $fragment, 'Фрагмент кончается на границе предложения');
        }
        self::assertSame(
            preg_replace('/\s+/u', ' ', trim($first.' '.$second)),
            preg_replace('/\s+/u', ' ', implode(' ', $fragments)),
            'Ни одно слово не потеряно',
        );
    }

    public function testSentenceLongerThanFragmentIsCutByWords(): void
    {
        $fragments = Splitter::split(str_repeat('слово ', 60), 100);

        self::assertGreaterThan(3, \count($fragments));
        foreach ($fragments as $fragment) {
            self::assertLessThanOrEqual(100, mb_strlen($fragment));
            self::assertStringEndsWith('слово', $fragment);
        }
    }
}
