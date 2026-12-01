<?php

declare(strict_types=1);

namespace XDep\RagBundle\Tests;

use PHPUnit\Framework\TestCase;
use XDep\RagBundle\Text\Words;

final class WordsTest extends TestCase
{
    public function testWordFormsBecomeOneWord(): void
    {
        $words = new Words();

        self::assertSame($words->of('гарантийный талон'), $words->of('Гарантийного талона'));
        self::assertSame($words->of('покупатель'), $words->of('покупателях'));
        self::assertSame($words->of('товары'), $words->of('товаров'));
        self::assertSame($words->of('ещё ёлка'), $words->of('еще елка'), 'Буквы «ё» и «е» не различаются');
    }

    public function testServiceWordsAndGreetingsAreDropped(): void
    {
        $words = new Words();

        self::assertSame($words->of('отменить заказ'), $words->of('Здравствуйте! Подскажите, пожалуйста, как мне отменить заказ?'));
        self::assertSame([], $words->of('А что если я не…'));
    }

    public function testNumbersLatinAndShortWordsStayAsTheyAre(): void
    {
        self::assertSame(['30', 'iphone', '15', 'pro', 'кот'], (new Words())->of('30, iPhone 15 Pro, кот'));
    }

    public function testSynonymsCollapseToMainWordOfGroup(): void
    {
        $words = new Words([['приема', 'приём', 'прием', 'транзит'], ['потерять', 'потерял', 'утеря', 'утерян']]);

        self::assertSame($words->of('приема'), $words->of('приём'), 'Форма, которую основа не ловит, задана в настройках');
        self::assertSame($words->of('приёма'), $words->of('транзита'));
        self::assertSame($words->of('потерял'), $words->of('утерян'));
        self::assertSame($words->of('потерять'), $words->of('потеряю'), 'Форма, которой в группе нет, находит группу по общему началу основы');
        self::assertSame($words->of('приема'), $words->of('транзитом'));
        self::assertNotSame($words->of('приема'), $words->of('потерять'));
        self::assertNotSame($words->of('приема'), $words->of('при'), 'Короткая основа не превращает предлог в слово группы');
    }

    public function testWithoutSynonymsIrregularFormStaysDifferent(): void
    {
        $words = new Words();

        self::assertNotSame($words->of('приём'), $words->of('приёма'), 'Это известная слабость приведения к основе — её закрывают синонимы');
    }
}
