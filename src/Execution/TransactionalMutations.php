<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Nuwave\Lighthouse\Execution\Arguments\PendingConnects;

class TransactionalMutations
{
    protected bool $shouldTransact;

    public function __construct(
        protected DatabaseManager $databaseManager,
        ConfigRepository $configRepository,
    ) {
        $this->shouldTransact = $configRepository->get('lighthouse.transactional_mutations');
    }

    /**
     * @template TResult
     *
     * @param  \Closure(): TResult  $mutation
     *
     * @return TResult
     */
    public function execute(\Closure $mutation, ?string $connectionName)
    {
        if (! $this->shouldTransact) {
            return $mutation();
        }

        $connection = $this->databaseManager->connection($connectionName);

        return $connection->transaction(
            fn (): mixed => Container::getInstance()
                ->make(PendingConnects::class)
                ->within(connectionName: $connection->getName(), mutation: $mutation),
        );
    }
}
