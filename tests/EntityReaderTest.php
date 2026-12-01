<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\RagBundle\Attribute\Field;
use XDep\RagBundle\Attribute\Knowledge;
use XDep\RagBundle\Attribute\Personal;
use XDep\RagBundle\Source\EntityReader;

final class EntityReaderTest extends TestCase
{
    public function testOnlyMarkedFieldsAreRead(): void
    {
        $shape = EntityReader::shape(MarkedPromotion::class);
        self::assertNotNull($shape);
        self::assertNull($shape->refusal);
        self::assertSame('promotions', $shape->key);

        $record = EntityReader::record($shape, new MarkedPromotion(), '5');

        self::assertNotNull($record);
        self::assertSame('5', $record->id);
        self::assertSame('Акция «Осенняя»', $record->title);
        self::assertSame("Скидка для новых покупателей.\nПромокод: OSEN\nДействует до: 30.11.2026", $record->text);
        self::assertStringNotContainsString('служебная', $record->text, 'Поле без пометки не читается');
        self::assertSame('/promo/5', $record->url);
        self::assertSame('2026-11-01 00:00:00', $record->validFrom?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-01 00:00:00', $record->validUntil?->format('Y-m-d H:i:s'), 'Дата без времени считается включительно');
    }

    public function testUnpublishedAndEmptyRecordsAreNotRead(): void
    {
        $shape = EntityReader::shape(MarkedPromotion::class);
        self::assertNotNull($shape);

        $draft = new MarkedPromotion();
        $draft->active = false;
        self::assertNull(EntityReader::record($shape, $draft, '5'));

        $empty = new MarkedPromotion();
        $empty->description = '';
        $empty->code = null;
        $empty->until = null;
        self::assertNull(EntityReader::record($shape, $empty, '5'), 'Отвечать по записи без текста нечем');
    }

    public function testEntityWithPersonalFieldIsRefusedEntirely(): void
    {
        $shape = EntityReader::shape(MarkedCustomer::class);

        self::assertNotNull($shape);
        self::assertSame('есть персональные поля: phone', $shape->refusal);
    }

    public function testBrokenMarkupIsRefusedWithReason(): void
    {
        self::assertSame('нужно ровно одно поле с названием записи', EntityReader::shape(NoTitle::class)?->refusal);
        self::assertSame('нет ни одного поля с текстом', EntityReader::shape(NoText::class)?->refusal);
        self::assertNull(EntityReader::shape(\stdClass::class), 'Класс без атрибута — не источник знаний');
    }

    public function testEntityWithBadKeyIsRefusedWithReason(): void
    {
        $refusal = EntityReader::shape(BadKey::class)?->refusal;

        self::assertNotNull($refusal);
        self::assertStringContainsString('от 1 до 64 знаков', $refusal);
    }
}

#[Knowledge('promotions', 'Акции')]
final class MarkedPromotion
{
    #[Field(Field::TITLE)]
    public string $title = 'Акция «Осенняя»';
    #[Field]
    public string $description = 'Скидка для новых покупателей.';
    #[Field(label: 'Промокод')]
    public ?string $code = 'OSEN';
    public string $note = 'служебная заметка';
    #[Field(Field::VALID_FROM)]
    public ?\DateTimeImmutable $from;
    #[Field(Field::VALID_UNTIL)]
    #[Field(label: 'Действует до')]
    public ?\DateTimeImmutable $until;
    #[Field(Field::PUBLISHED)]
    public bool $active = true;

    public function __construct()
    {
        $this->from = new \DateTimeImmutable('2026-11-01');
        $this->until = new \DateTimeImmutable('2026-11-30');
    }

    #[Field(Field::URL)]
    public function url(): string
    {
        return '/promo/5';
    }
}

#[Knowledge('customers', 'Покупатели')]
final class MarkedCustomer
{
    #[Field(Field::TITLE)]
    public string $tariff = 'Тариф «Стандарт»';
    #[Field]
    public string $terms = 'Скидка на доставку.';
    #[Personal]
    public string $phone = '+7 900 000-00-00';
}

#[Knowledge('a', 'А')]
final class NoTitle
{
    #[Field]
    public string $text = 'Текст';
}

#[Knowledge('b', 'Б')]
final class NoText
{
    #[Field(Field::TITLE)]
    public string $title = 'Название';
}

#[Knowledge('Мои-статьи', 'Статьи')]
final class BadKey
{
    #[Field(Field::TITLE)]
    public string $title = 'Название';
    #[Field]
    public string $text = 'Текст';
}
