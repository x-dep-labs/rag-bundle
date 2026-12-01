<?php

// Собирает composer.dev.json рядом с composer.json модуля: тот же пакет плюс path-репозиторий соседнего ai-bundle.
// Разработка rag-bundle вместе с неопубликованным ai-bundle: COMPOSER=composer.dev.json composer update.
//     php tools/dev-composer.php [каталог модуля] [путь к ai-bundle]
declare(strict_types=1);

$dir = $argv[1] ?? dirname(__DIR__);
$aiPath = $argv[2] ?? '../ai-bundle';
$j = json_decode((string) file_get_contents("$dir/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$j['repositories'] = [['type' => 'path', 'url' => $aiPath, 'options' => ['symlink' => true, 'versions' => ['x-dep/ai-bundle' => '2.0.x-dev']]]];
$j['minimum-stability'] = 'dev';
$j['prefer-stable'] = true;
file_put_contents("$dir/composer.dev.json", json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
