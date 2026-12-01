<?php

declare(strict_types=1);

namespace XDep\RagBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Source\Sources;

/**
 * Пересборка индекса вручную. Нужна после первой установки и после правок, сделанных мимо Doctrine:
 * загрузки данных запросом, обмена с учётной системой.
 */
#[AsCommand(name: 'xdep:rag:reindex', description: 'Пересобрать индекс базы знаний: все источники или один')]
final class ReindexCommand extends Command
{
    public function __construct(
        private readonly Sources $sources,
        private readonly Index $index,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('source', InputArgument::OPTIONAL, 'Ключ источника; без него пересобираются все');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $all = $this->sources->all();
        $only = $input->getArgument('source');
        if (null !== $only && !isset($all[$only])) {
            $output->writeln(\sprintf('Источника «%s» нет. Есть: %s.', $only, implode(', ', array_keys($all)) ?: 'ни одного'));

            return Command::FAILURE;
        }

        $failed = false;
        foreach (null === $only ? $all : [$only => $all[$only]] as $key => $source) {
            try {
                $done = $this->index->rebuild($source);
                $output->writeln(\sprintf('%s: записей %d, фрагментов %d.', $key, $done['records'], $done['fragments']));
            } catch (\Throwable $error) {
                $failed = true;
                $output->writeln(\sprintf('%s: не пересобран — %s', $key, $error->getMessage()));
            }
        }
        if (null === $only) {
            $this->index->forgetAllExcept(array_keys($all));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
