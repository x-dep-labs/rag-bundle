<?php

declare(strict_types=1);

namespace XDep\RagBundle\Text;

/**
 * Начальные формы слов для сравнения названий и других коротких фраз. Без тематических синонимов базы знаний: годится для сравнения названий в коде проекта.
 */
interface WordForms
{
    /**
     * @return list<string> значимые слова текста в начальной форме
     */
    public function of(string $text): array;
}
