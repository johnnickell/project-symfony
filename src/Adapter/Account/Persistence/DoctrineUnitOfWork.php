<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use Doctrine\ORM\EntityManagerInterface;
use Fight\Common\Adapter\Persistence\Doctrine\DbalTransactionalUnitOfWork;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use LogicException;

/**
 * Class DoctrineUnitOfWork
 *
 * Flushes the EntityManager before the owning connection commits.
 */
final readonly class DoctrineUnitOfWork implements TransactionalUnitOfWork
{
    private DbalTransactionalUnitOfWork $transaction;

    /**
     * Constructs DoctrineUnitOfWork
     */
    public function __construct(private EntityManagerInterface $manager)
    {
        $this->transaction = new DbalTransactionalUnitOfWork($manager->getConnection());
    }

    /**
     * @inheritDoc
     */
    public function commitTransactional(callable $operation): mixed
    {
        if ($this->isClosed()) {
            throw new LogicException('The account unit of work is closed.');
        }

        return $this->transaction->commitTransactional(function () use ($operation): mixed {
            try {
                $result = $operation();
                $this->manager->flush();

                return $result;
            } finally {
                $this->manager->clear();
            }
        });
    }

    /**
     * @inheritDoc
     */
    public function isClosed(): bool
    {
        return $this->transaction->isClosed() || !$this->manager->isOpen();
    }
}
