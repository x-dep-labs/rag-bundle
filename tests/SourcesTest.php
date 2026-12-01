<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\RagBundle\Source\Record;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Tests\Support\ListSource;

final class SourcesTest extends TestCase
{
    public function testSourceWithBadKeyIsRefusedWithReasonAndNotListed(): void
    {
        $good = new ListSource('articles', [new Record('1', 'Доставка', 'Текст.')]);
        $bad = new ListSource('Мои статьи', []);
        $sources = new Sources([$good, $bad]);

        self::assertSame(['articles'], array_keys($sources->all()));
        self::assertArrayHasKey(ListSource::class, $sources->refused());
        self::assertStringContainsString('«Мои статьи»', $sources->refused()[ListSource::class]);
        self::assertStringContainsString('от 1 до 64 знаков', $sources->refused()[ListSource::class]);
    }
}
