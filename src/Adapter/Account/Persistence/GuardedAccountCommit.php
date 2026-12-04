<?php

declare(strict_types=1);

namespace App\Adapter\Account\Persistence;

use Closure;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use LogicException;

/**
 * Class GuardedAccountCommit
 *
 * Runs a request's check inside the next released handler's transaction, not around its event dispatch
 */
final class GuardedAccountCommit implements TransactionalUnitOfWork
{
    /** @var (Closure(): void)|null */
    private ?Closure $guard = null;

    /**
     * Constructs GuardedAccountCommit
     */
    public function __construct(private readonly TransactionalUnitOfWork $underlying)
    {
    }

    /**
     * Applies a commit check to one synchronous trusted dispatch; CLI and later dispatches stay unguarded
     *
     * @phpstan-param Closure(): void $guard
     * @phpstan-param Closure(): void $dispatch
     */
    public function dispatch(Closure $guard, Closure $dispatch): void
    {
        if ($this->guard !== null) {
            throw new LogicException('An account commit check is already scoped.');
        }

        $this->guard = $guard;
        try {
            $dispatch();
            if ($this->guard !== null) {
                throw new LogicException('The account handler did not reach its guarded transaction.');
            }
        } finally {
            $this->guard = null;
        }
    }

    /**
     * @inheritDoc
     */
    public function commitTransactional(callable $operation): mixed
    {
        $guard = $this->guard;
        $this->guard = null;

        return $this->underlying->commitTransactional(static function () use ($guard, $operation): mixed {
            $guard?->__invoke();

            return $operation();
        });
    }

    /**
     * @inheritDoc
     */
    public function isClosed(): bool
    {
        return $this->underlying->isClosed();
    }
}
