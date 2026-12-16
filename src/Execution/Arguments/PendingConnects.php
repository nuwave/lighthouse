<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Checks nested connects on `BelongsTo` and `MorphTo`, deferring each pending connect until the transactional mutation that covers it finishes.
 */
class PendingConnects
{
    /** Stays below the bound parameter limit of SQL Server, which is 2100. */
    protected const MAX_BOUND_KEYS = 1000;

    protected ?ConnectionInterface $connection = null;

    /** @var array<string, \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>> */
    protected array $relations = [];

    /**
     * Run the mutation and check its pending connects, joining a transactional mutation that is already running.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $mutation
     *
     * @return TResult
     */
    public function within(ConnectionInterface $connection, \Closure $mutation): mixed
    {
        if ($this->connection !== null) {
            $relationsBefore = $this->relations;
            try {
                return $mutation();
            } catch (\Throwable $throwable) {
                // Only a rollback on the tracked connection undoes the writes these connects made.
                if ($connection === $this->connection) {
                    $this->relations = $relationsBefore;
                }

                throw $throwable;
            }
        }

        $this->connection = $connection;
        try {
            $result = $mutation();
            $this->assertAll();
            $this->reloadRelationsLoadedBeforeTheirTarget();

            return $result;
        } finally {
            $this->connection = null;
            $this->relations = [];
        }
    }

    /** @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation */
    public function connectBelongsTo(BelongsTo $relation, mixed $id): void
    {
        $this->checkOrDefer(
            relation: $relation,
            target: ConnectTarget::ofBelongsTo($relation),
            id: $id,
        );
        $relation->associate($id);
    }

    /** @param  \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation */
    public function connectMorphTo(MorphTo $relation, mixed $morphType, mixed $id): void
    {
        $target = ConnectTarget::ofMorphTo(
            relation: $relation,
            morphType: $morphType,
        );
        $this->checkOrDefer(
            relation: $relation,
            target: $target,
            id: $id,
        );

        $related = $target->related;
        $related->setAttribute($related->getKeyName(), $id);

        $relation->associate($related);
    }

    /**
     * Check the connect when the covering transactional mutation finishes, or right away when none covers both models or the child has a composite key.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     */
    protected function checkOrDefer(BelongsTo $relation, ConnectTarget $target, mixed $id): void
    {
        $child = $relation->getChild();
        if (
            $this->connection === null
            || ! $target->isOn($this->connection)
            || $this->connection !== $child->getConnection()
            // @phpstan-ignore function.alreadyNarrowedType (composite keys are arrays despite the PHPDoc)
            || ! is_string($child->getKeyName())
        ) {
            $target->assertExists($id);

            return;
        }

        $childID = spl_object_id($child);
        $this->relations["{$childID}|{$this->childGroup($relation)}"] = $relation;
    }

    /** A refresh, as `@createMany` does, loads a connected relation as null or its default before its target exists. */
    protected function reloadRelationsLoadedBeforeTheirTarget(): void
    {
        foreach ($this->relations as $relation) {
            $child = $relation->getChild();
            $name = $relation->getRelationName();
            if (! $child->relationLoaded($name)) {
                continue;
            }

            $loaded = $child->getRelation($name);
            if ($loaded === null || ! $loaded->exists) {
                // Eager, so apps that prevent lazy loading can still resolve it.
                $child->load($name);
            }
        }
    }

    protected function assertAll(): void
    {
        $children = $this->pendingChildren();
        $targets = $this->targets($children);
        foreach ($targets as ['target' => $target, 'ids' => $ids]) {
            foreach (array_chunk(array_unique($ids), static::MAX_BOUND_KEYS) as $idsChunk) {
                $target->assertAllExist($idsChunk);
            }
        }
    }

    /**
     * @return array<string, array{
     *     relation: \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>,
     *     childKeys: array<int, mixed>,
     * }>
     */
    protected function pendingChildren(): array
    {
        $children = [];
        foreach ($this->relations as $relation) {
            $child = $relation->getChild();
            // A rolled back deletion leaves `exists` false while the row is back.
            $childKey = $child->getRawOriginal($child->getKeyName());
            if ($childKey === null) {
                continue;
            }

            $group = $this->childGroup($relation);
            $children[$group] ??= [
                'relation' => $relation,
                'childKeys' => [],
            ];
            $children[$group]['childKeys'][] = $childKey;
        }

        return $children;
    }

    /** @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation */
    protected function childGroup(BelongsTo $relation): string
    {
        $target = $relation instanceof MorphTo
            ? $relation->getMorphType()
            : ConnectTarget::ofBelongsTo($relation)->group();

        return $relation->getChild()::class . "|{$relation->getQualifiedForeignKeyName()}|{$target}";
    }

    /**
     * @param  array<string, array{
     *     relation: \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>,
     *     childKeys: array<int, mixed>,
     * }>  $children
     *
     * @return array<string, array{
     *     target: \Nuwave\Lighthouse\Execution\Arguments\ConnectTarget,
     *     ids: array<int, mixed>,
     * }>
     */
    protected function targets(array $children): array
    {
        $targets = [];
        foreach ($children as ['relation' => $relation, 'childKeys' => $childKeys]) {
            foreach (array_chunk($childKeys, static::MAX_BOUND_KEYS) as $childKeysChunk) {
                foreach ($this->storedTargets($relation, $childKeysChunk) as [$target, $id]) {
                    $group = $target->group();
                    $targets[$group] ??= [
                        'target' => $target,
                        'ids' => [],
                    ];
                    $targets[$group]['ids'][] = $id;
                }
            }
        }

        return $targets;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $childKeys
     *
     * @return iterable<array{\Nuwave\Lighthouse\Execution\Arguments\ConnectTarget, mixed}>
     */
    protected function storedTargets(BelongsTo $relation, array $childKeys): iterable
    {
        $foreignKey = $relation->getForeignKeyName();
        $storedChildren = $this->storedChildren($relation, $childKeys);

        if (! $relation instanceof MorphTo) {
            $target = ConnectTarget::ofBelongsTo($relation);
            foreach ($storedChildren->pluck($foreignKey) as $id) {
                yield [$target, $id];
            }

            return;
        }

        $connection = $this->connection;
        assert($connection !== null, 'stored targets are only read within a transactional mutation');

        $morphType = $relation->getMorphType();
        foreach ($storedChildren->get([$foreignKey, $morphType]) as $storedChild) {
            $target = ConnectTarget::ofMorphTo(
                relation: $relation,
                morphType: $storedChild->{$morphType},
            );
            // Checked when connected, the rollback cannot undo writes on another connection.
            if (! $target->isOn($connection)) {
                continue;
            }

            yield [$target, $storedChild->{$foreignKey}];
        }
    }

    /**
     * A global scope hiding a child does not make its foreign key valid.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $childKeys
     */
    protected function storedChildren(BelongsTo $relation, array $childKeys): QueryBuilder
    {
        return $relation->getChild()
            ->newQueryWithoutScopes()
            ->useWritePdo()
            ->whereKey($childKeys)
            ->whereNotNull($relation->getQualifiedForeignKeyName())
            ->toBase();
    }
}
