<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Nuwave\Lighthouse\Execution\Arguments\PendingConnects;

class TransactionalMutations
{
    protected bool $shouldTransact;

    public function __construct(
        protected DatabaseManager $databaseManager,
        ConfigRepository $configRepository,
        protected PendingConnects $pendingConnects,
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
            fn (): mixed => $this->pendingConnects->within($connection->getName(), $mutation),
        );
    }
}
