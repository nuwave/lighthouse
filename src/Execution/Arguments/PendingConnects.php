<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Defers the existence check of nested `connect` operations until the end of the mutation.
 */
class PendingConnects
{
    protected bool $isOpen = false;

    protected ?string $connectionName = null;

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
    public function within(?string $connectionName, \Closure $mutation): mixed
    {
        if ($this->isOpen) {
            return $mutation();
        }

        $this->isOpen = true;
        $this->connectionName = $connectionName;
        try {
            $result = $mutation();
            $this->assertAll();

            return $result;
        } finally {
            $this->isOpen = false;
            $this->connectionName = null;
            $this->relations = [];
        }
    }

    /**
     * Check the connect at the end of the scope, or right away when no scope covers both models.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     */
    public function connect(BelongsTo $relation, Model $related, string $qualifiedKey, mixed $id): void
    {
        $child = $relation->getChild();
        if (
            ! $this->isOpen
            || $this->connectionName !== $related->getConnection()->getName()
            || $this->connectionName !== $child->getConnection()->getName()
        ) {
            NestedBelongsTo::assertConnectable($related, $qualifiedKey, $id);

            return;
        }

        $this->relations[spl_object_id($child) . ':' . $relation->getForeignKeyName()] = $relation;
    }

    protected function assertAll(): void
    {
        /** @var array<string, array{relation: \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>, keys: array<int, mixed>}> $groups */
        $groups = [];

        foreach ($this->relations as $relation) {
            $child = $relation->getChild();
            if (! $child->exists) {
                continue;
            }

            $group = $child::class . '|' . $relation->getRelationName();
            $groups[$group] ??= [
                'relation' => $relation,
                'keys' => [],
            ];
            $groups[$group]['keys'][] = $child->getKey();
        }

        foreach ($groups as ['relation' => $relation, 'keys' => $keys]) {
            $relation instanceof MorphTo
                ? $this->assertMorphToExists($relation, $keys)
                : $this->assertBelongsToExists($relation, $keys);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $keys
     */
    protected function assertBelongsToExists(BelongsTo $relation, array $keys): void
    {
        $foreignKey = $relation->getForeignKeyName();
        $missingID = $this->childrenOf($relation, $keys)
            ->whereDoesntHave($relation->getRelationName())
            ->value($foreignKey);

        if ($missingID !== null) {
            throw NestedBelongsTo::nonExisting($relation->getRelated(), $missingID);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $keys
     */
    protected function assertMorphToExists(MorphTo $relation, array $keys): void
    {
        $morphType = $relation->getMorphType();
        $morphTypes = $this->childrenOf($relation, $keys)
            ->distinct()
            ->pluck($morphType);

        foreach ($morphTypes as $type) {
            $related = $relation->createModelByType($type);
            $missingID = $this->childrenOf($relation, $keys)
                ->where($morphType, $type)
                ->whereDoesntHaveMorph($relation->getRelationName(), [$related::class])
                ->value($relation->getForeignKeyName());

            if ($missingID !== null) {
                throw NestedBelongsTo::nonExisting($related, $missingID);
            }
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $keys
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected function childrenOf(BelongsTo $relation, array $keys): Builder
    {
        return $relation->getChild()
            ->newQuery()
            ->useWritePdo()
            ->whereKey($keys)
            ->whereNotNull($relation->getQualifiedForeignKeyName());
    }
}
