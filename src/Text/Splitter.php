<?php

declare(strict_types=1);

namespace XDep\RagBundle\Text;

/**
 * Делит текст записи на фрагменты не длиннее заданного. Режет по абзацам, длинный абзац — по предложениям,
 * слишком длинное предложение — по словам. Короткие соседние части склеиваются обратно.
 */
final class Splitter
{
    /**
     * @return list<string>
     */
    public static function split(string $text, int $size): array
    {
        $text = trim((string) preg_replace('/\r\n?/', "\n", $text));
        if ('' === $text) {
            return [];
        }

        // Часть текста и то, чем она приклеивается к предыдущей: абзацы — переводом строки, предложения — пробелом.
        $parts = [];
        foreach (preg_split('/\n\s*\n/u', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ('' === $paragraph) {
                continue;
            }
            if (mb_strlen($paragraph) <= $size) {
                $parts[] = [$paragraph, "\n"];
                continue;
            }
            $glue = "\n";
            foreach (preg_split('/(?<=[.!?…])\s+/u', $paragraph) ?: [] as $sentence) {
                while (mb_strlen($sentence) > $size) {
                    $cut = mb_strrpos(mb_substr($sentence, 0, $size), ' ') ?: $size;
                    $parts[] = [trim(mb_substr($sentence, 0, $cut)), $glue];
                    $sentence = trim(mb_substr($sentence, $cut));
                    $glue = ' ';
                }
                if ('' !== $sentence) {
                    $parts[] = [$sentence, $glue];
                    $glue = ' ';
                }
            }
        }

        $fragments = [];
        $current = '';
        foreach ($parts as [$part, $glue]) {
            if ('' !== $current && mb_strlen($current) + 1 + mb_strlen($part) > $size) {
                $fragments[] = $current;
                $current = '';
            }
            $current = '' === $current ? $part : $current.$glue.$part;
        }
        if ('' !== $current) {
            $fragments[] = $current;
        }

        return $fragments;
    }
}
