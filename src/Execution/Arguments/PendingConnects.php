<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Defers the existence check of nested `connect` operations until the end of the mutation.
 */
class PendingConnects
{
    /** Stays below the bound parameter limit of SQL Server, which is 2100. */
    protected const MAX_BOUND_KEYS = 1000;

    protected ?ConnectionInterface $connection = null;

    /** @var array<string, \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>> */
    protected array $relations = [];

    /**
     * Run the mutation and check all connects it deferred, joining a scope that is already open.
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

    /**
     * Check the connect at the end of the scope, or right away when no scope covers both models or the child has a composite key.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     */
    public function connect(BelongsTo $relation, Model $related, string $qualifiedKey, mixed $id): void
    {
        $child = $relation->getChild();
        if (
            $this->connection === null
            || $this->connection !== $related->getConnection()
            || $this->connection !== $child->getConnection()
            // @phpstan-ignore function.alreadyNarrowedType (composite keys are arrays despite the PHPDoc)
            || ! is_string($child->getKeyName())
        ) {
            NestedBelongsTo::assertConnectable(
                related: $related,
                qualifiedKey: $qualifiedKey,
                id: $id,
            );

            return;
        }

        $childID = spl_object_id($child);
        $this->relations["{$childID}|{$this->childGroup($relation)}"] = $relation;
    }

    /** A refresh, as `@createMany` does, loads a connected relation as null before its target exists. */
    protected function reloadRelationsLoadedBeforeTheirTarget(): void
    {
        foreach ($this->relations as $relation) {
            $child = $relation->getChild();
            $name = $relation->getRelationName();
            if ($child->relationLoaded($name) && $child->getRelation($name) === null) {
                // Eager, so apps that prevent lazy loading can still resolve it.
                $child->load($name);
            }
        }
    }

    protected function assertAll(): void
    {
        $children = $this->pendingChildren();
        $targets = $this->targets($children);
        foreach ($targets as ['related' => $related, 'qualifiedKey' => $qualifiedKey, 'ids' => $ids]) {
            foreach (array_chunk(array_unique($ids), static::MAX_BOUND_KEYS) as $idsChunk) {
                $this->assertExist(
                    related: $related,
                    qualifiedKey: $qualifiedKey,
                    ids: $idsChunk,
                );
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
            : $relation->getRelated()::class . "|{$relation->getQualifiedOwnerKeyName()}";

        return $relation->getChild()::class . "|{$relation->getQualifiedForeignKeyName()}|{$target}";
    }

    /**
     * @param  array<string, array{relation: \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>, childKeys: array<int, mixed>}>  $children
     *
     * @return array<string, array{related: \Illuminate\Database\Eloquent\Model, qualifiedKey: string, ids: array<int, mixed>}>
     */
    protected function targets(array $children): array
    {
        $targets = [];
        foreach ($children as ['relation' => $relation, 'childKeys' => $childKeys]) {
            foreach (array_chunk($childKeys, static::MAX_BOUND_KEYS) as $childKeysChunk) {
                foreach ($this->storedTargets($relation, $childKeysChunk) as [$related, $qualifiedKey, $id]) {
                    $group = $related::class . "|{$qualifiedKey}";
                    $targets[$group] ??= [
                        'related' => $related,
                        'qualifiedKey' => $qualifiedKey,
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
     * @return iterable<array{\Illuminate\Database\Eloquent\Model, string, mixed}>
     */
    protected function storedTargets(BelongsTo $relation, array $childKeys): iterable
    {
        $foreignKey = $relation->getForeignKeyName();
        $storedChildren = $this->storedChildren($relation, $childKeys);

        if (! $relation instanceof MorphTo) {
            foreach ($storedChildren->pluck($foreignKey) as $id) {
                yield [$relation->getRelated(), $relation->getQualifiedOwnerKeyName(), $id];
            }

            return;
        }

        $morphType = $relation->getMorphType();
        foreach ($storedChildren->get([$foreignKey, $morphType]) as $storedChild) {
            $related = $this->morphTarget($relation->getChild(), $storedChild->{$morphType});
            // Checked when connected, the rollback cannot undo writes on another connection.
            if ($related->getConnection() !== $this->connection) {
                continue;
            }

            yield [$related, $related->getQualifiedKeyName(), $storedChild->{$foreignKey}];
        }
    }

    /** Unlike `MorphTo::createModelByType()`, does not inherit the connection of the type the relation was built for. */
    protected function morphTarget(Model $child, string $morphType): Model
    {
        $class = Model::getActualClassNameForMorph($morphType);
        $related = new $class();
        assert($related instanceof Model);

        if ($related->getConnectionName() === null) {
            $related->setConnection($child->getConnectionName());
        }

        return $related;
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

    /** @param  array<int, mixed>  $ids */
    protected function assertExist(Model $related, string $qualifiedKey, array $ids): void
    {
        $existingIDs = $related->newQuery()
            ->useWritePdo()
            ->whereIn($qualifiedKey, $ids)
            ->toBase()
            ->select($qualifiedKey)
            ->pluck($qualifiedKey)
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        foreach ($ids as $id) {
            // The database may consider keys equal that differ in PHP, e.g. by letter case.
            if (! in_array((string) $id, $existingIDs, true)) {
                NestedBelongsTo::assertConnectable(
                    related: $related,
                    qualifiedKey: $qualifiedKey,
                    id: $id,
                );
            }
        }
    }
}
