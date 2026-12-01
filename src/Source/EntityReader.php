<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

use XDep\RagBundle\Attribute\Field;
use XDep\RagBundle\Attribute\Knowledge;
use XDep\RagBundle\Attribute\Personal;

/**
 * Читает сущность по её атрибутам. Берёт только поля с пометкой {@see Field}; всё прочее не трогает.
 */
final class EntityReader
{
    /** @var array<class-string, EntityShape|false> */
    private static array $shapes = [];

    /**
     * Разметка класса или null, если класс не объявлен источником знаний.
     *
     * @param class-string $class
     */
    public static function shape(string $class): ?EntityShape
    {
        return (self::$shapes[$class] ??= self::read($class)) ?: null;
    }

    /**
     * Чем ключ источника не годится для индекса, или null, если годится.
     */
    public static function keyProblem(string $key): ?string
    {
        return 1 === preg_match('/^[a-z0-9_]{1,64}$/', $key) ? null : 'ключ источника — от 1 до 64 знаков: строчные латинские буквы, цифры и «_»';
    }

    /**
     * Запись для индекса или null, если по этой записи отвечать нельзя.
     */
    public static function record(EntityShape $shape, object $entity, string $id): ?Record
    {
        $title = '';
        $lines = [];
        $url = $from = $until = null;
        foreach ($shape->fields as $field) {
            $value = ($field['read'])($entity);
            switch ($field['role']) {
                case Field::PUBLISHED:
                    if (!$value) {
                        return null;
                    }
                    break;
                case Field::TITLE:
                    $title = self::asText($value);
                    break;
                case Field::URL:
                    $url = '' === self::asText($value) ? null : self::asText($value);
                    break;
                case Field::VALID_FROM:
                    $from = $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value) : null;
                    break;
                case Field::VALID_UNTIL:
                    $until = $value instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($value) : null;
                    // «До 30 ноября» значит, что тридцатого запись ещё действует.
                    if (null !== $until && '00:00:00' === $until->format('H:i:s')) {
                        $until = $until->modify('+1 day');
                    }
                    break;
                default:
                    $text = self::asText($value);
                    if ('' !== $text) {
                        $lines[] = null === $field['label'] ? $text : $field['label'].': '.$text;
                    }
            }
        }
        if ('' === $title || [] === $lines) {
            // Запись без названия или без текста — пустая: отвечать по ней нечем.
            return null;
        }

        return new Record($id, $title, implode("\n", $lines), $url, $from, $until);
    }

    /**
     * @param class-string $class
     */
    private static function read(string $class): EntityShape|false
    {
        $reflection = new \ReflectionClass($class);
        $knowledge = ($reflection->getAttributes(Knowledge::class)[0] ?? null)?->newInstance();
        if (null === $knowledge) {
            return false;
        }

        $fields = [];
        $personal = [];
        foreach ($reflection->getProperties() as $property) {
            if ([] !== $property->getAttributes(Personal::class)) {
                $personal[] = $property->getName();
            }
            foreach ($property->getAttributes(Field::class) as $attribute) {
                $field = $attribute->newInstance();
                $fields[] = ['role' => $field->role, 'label' => $field->label, 'read' => static fn (object $entity): mixed => $property->getValue($entity)];
            }
        }
        foreach ($reflection->getMethods() as $method) {
            foreach ($method->getAttributes(Field::class) as $attribute) {
                $field = $attribute->newInstance();
                $fields[] = ['role' => $field->role, 'label' => $field->label, 'read' => static fn (object $entity): mixed => $method->invoke($entity)];
            }
        }

        $titles = \count(array_filter($fields, static fn (array $f): bool => Field::TITLE === $f['role']));
        $texts = \count(array_filter($fields, static fn (array $f): bool => Field::TEXT === $f['role']));
        $refusal = match (true) {
            null !== self::keyProblem($knowledge->key) => self::keyProblem($knowledge->key),
            [] !== $personal => 'есть персональные поля: '.implode(', ', $personal),
            1 !== $titles => 'нужно ровно одно поле с названием записи',
            0 === $texts => 'нет ни одного поля с текстом',
            default => null,
        };

        return new EntityShape($class, $knowledge->key, $knowledge->label, $fields, $refusal);
    }

    private static function asText(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'да' : 'нет',
            $value instanceof \DateTimeInterface => $value->format('00:00:00' === $value->format('H:i:s') ? 'd.m.Y' : 'd.m.Y H:i'),
            $value instanceof \BackedEnum => (string) $value->value,
            \is_scalar($value), $value instanceof \Stringable => trim((string) $value),
            default => '',
        };
    }
}
