<?php

declare(strict_types=1);

namespace XDep\RagBundle\Source;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Источник знаний из сущности Doctrine, размеченной атрибутами.
 */
final class EntitySource implements KnowledgeSource
{
    public function __construct(
        private readonly EntityShape $shape,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function key(): string
    {
        return $this->shape->key;
    }

    public function label(): string
    {
        return $this->shape->label;
    }

    public function records(): iterable
    {
        $metadata = $this->em->getClassMetadata($this->shape->class);
        foreach ($this->em->getRepository($this->shape->class)->findAll() as $entity) {
            $record = EntityReader::record($this->shape, $entity, implode('-', $metadata->getIdentifierValues($entity)));
            if (null !== $record) {
                yield $record;
            }
        }
    }
}
