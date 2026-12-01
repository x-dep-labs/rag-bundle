<?php

declare(strict_types=1);

namespace XDep\RagBundle;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use XDep\AiBundle\Admin\AdminSection;
use XDep\AiBundle\Turn\TurnFinished;
use XDep\RagBundle\Command\ReindexCommand;
use XDep\RagBundle\Controller\AdminController;
use XDep\RagBundle\Doctrine\ModuleTables;
use XDep\RagBundle\Doctrine\ReindexOnChange;
use XDep\RagBundle\Gaps\GapLog;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Search\KnowledgeGrounding;
use XDep\RagBundle\Search\Search;
use XDep\RagBundle\Source\KnowledgeSource;
use XDep\RagBundle\Source\Sources;
use XDep\RagBundle\Text\WordForms;
use XDep\RagBundle\Text\Words;

use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * RAG: источники знаний, разметка полей, индекс, поиск по словам, вопросы без ответа.
 *
 * Для ИИ-ядра модуль — поставщик сведений с ключом «knowledge». Навык, у которого в настройке
 * grounding стоит этот ключ, отвечает только по найденным фрагментам базы знаний.
 */
final class XDepRagBundle extends AbstractBundle
{
    protected string $extensionAlias = 'xdep_rag';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->integerNode('fragment_size')->defaultValue(600)->min(200)->max(2000)->info('Наибольшая длина фрагмента записи, знаков.')->end()
                ->integerNode('fragments_per_turn')->defaultValue(4)->min(1)->max(10)->info('Сколько фрагментов получает модель на один вопрос.')->end()
                ->arrayNode('synonyms')
                    ->info('Группы слов с одним смыслом. Первое слово группы — главное. Сюда же идут формы, которые не сводятся к общей основе.')
                    ->arrayPrototype()->scalarPrototype()->end()->end()
                ->end()
                ->arrayNode('gaps')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('retention_days')->defaultValue(90)->min(1)->max(365)->info('Сколько дней хранится текст вопросов без ответа.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $connection = new Reference('database_connection');
        $clock = new Reference('clock');
        $logger = new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $services = $container->services();

        $builder->registerForAutoconfiguration(KnowledgeSource::class)->addTag('xdep_rag.source');

        $services->set(Words::class)->args([$config['synonyms']]);
        // Формы слов для кода проекта (сравнение названий) — без тематических синонимов базы знаний.
        $services->set('xdep_rag.word_forms', Words::class)->args([[]]);
        $services->alias(WordForms::class, 'xdep_rag.word_forms');
        $services->set(Sources::class)->args([tagged_iterator('xdep_rag.source'), new Reference('doctrine', ContainerInterface::NULL_ON_INVALID_REFERENCE)]);
        $services->set(Index::class)->args([$connection, new Reference(Words::class), $clock, $config['fragment_size']]);
        $services->set(Search::class)->args([new Reference(Index::class), new Reference(Words::class)]);
        $services->set(KnowledgeGrounding::class)
            ->args([new Reference(Search::class), $config['fragments_per_turn'], new Reference(Sources::class)])
            ->tag('xdep_ai.grounding');

        $services->set(GapLog::class)
            ->args([$connection, new Reference(Words::class), $clock, $config['gaps']['retention_days']])
            ->tag('kernel.event_listener', ['event' => TurnFinished::class, 'method' => 'note']);

        $services->set(ReindexOnChange::class)
            ->args([new Reference(Sources::class), new Reference(Index::class), $logger])
            ->tag('doctrine.event_listener', ['event' => 'onFlush'])
            ->tag('doctrine.event_listener', ['event' => 'postFlush']);
        $services->set(ModuleTables::class)
            ->args([$connection])
            ->tag('doctrine.event_listener', ['event' => 'postGenerateSchema']);

        $services->set(ReindexCommand::class)->args([new Reference(Sources::class), new Reference(Index::class)])->tag('console.command');

        $services->set(AdminController::class)
            ->autowire()
            ->autoconfigure()
            ->arg('$adminRole', '%xdep_ai.admin_role%')
            ->arg('$fragmentSize', $config['fragment_size'])
            ->arg('$perTurn', $config['fragments_per_turn'])
            ->arg('$logger', $logger)
            ->tag('controller.service_arguments');

        $services->set('xdep_rag.admin_section.knowledge', AdminSection::class)
            ->args(['База знаний', 'xdep_rag_admin_knowledge', 'xdep_rag_admin_', [KnowledgeGrounding::KEY]])
            ->tag('xdep_ai.admin_section');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', ['migrations_paths' => [
                'XDep\RagBundle\Migrations' => \dirname(__DIR__).'/migrations',
            ]]);
        }
    }
}
