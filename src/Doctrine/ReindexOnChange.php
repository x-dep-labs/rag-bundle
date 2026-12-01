<?php

declare(strict_types=1);

namespace XDep\RagBundle\Doctrine;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Psr\Log\LoggerInterface;
use XDep\RagBundle\Index\Index;
use XDep\RagBundle\Source\Sources;

/**
 * Пересобирает индекс источника сразу после того, как его запись сохранена, изменена или удалена.
 *
 * Правку записи сбой индекса не отменяет: запись сохранена, прежние фрагменты остались,
 * а сбой виден на странице настроек и исправляется кнопкой «Пересобрать».
 */
final class ReindexOnChange
{
    /** @var array<string, true> */
    private array $touched = [];

    public function __construct(
        private readonly Sources $sources,
        private readonly Index $index,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $work = $em->getUnitOfWork();
        $changed = [...$work->getScheduledEntityInsertions(), ...$work->getScheduledEntityUpdates(), ...$work->getScheduledEntityDeletions()];
        foreach ($changed as $entity) {
            foreach ($this->sources->keysAffectedBy($em->getClassMetadata($entity::class)->getName()) as $key) {
                $this->touched[$key] = true;
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $touched = array_keys($this->touched);
        $this->touched = [];
        foreach ($touched as $key) {
            $source = $this->sources->get($key);
            if (null === $source) {
                continue;
            }
            try {
                $this->index->rebuild($source);
            } catch (\Throwable $error) {
                $this->logger?->error('Индекс источника «{source}» не пересобран после правки записи: {message}', [
                    'source' => $key, 'message' => $error->getMessage(), 'exception' => $error,
                ]);
            }
        }
    }
}
