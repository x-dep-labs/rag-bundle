<?php

declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use XDep\RagBundle\Controller\AdminController;

/**
 * Раздел «База знаний» в настройках ИИ. Проект подключает этот файл под тем же адресом, что и настройки ИИ.
 */
return static function (RoutingConfigurator $routes): void {
    $routes->add('xdep_rag_admin_knowledge', '/knowledge')->controller([AdminController::class, 'knowledge'])->methods(['GET', 'POST']);
    $routes->add('xdep_rag_admin_reindex', '/knowledge/reindex')->controller([AdminController::class, 'reindex'])->methods(['POST']);
    $routes->add('xdep_rag_admin_gaps', '/knowledge/gaps')->controller([AdminController::class, 'gaps'])->methods(['GET']);
    $routes->add('xdep_rag_admin_gaps_cleanup', '/knowledge/gaps/cleanup')->controller([AdminController::class, 'cleanupGaps'])->methods(['POST']);
};
