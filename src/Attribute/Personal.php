<?php

declare(strict_types=1);

namespace XDep\RagBundle\Attribute;

/**
 * Персональное поле. Сущность с таким полем в индекс не попадает и модели не отдаётся:
 * её данные человек получает только через инструмент проекта, с проверкой владельца.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class Personal
{
}
