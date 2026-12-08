<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Nuwave\Lighthouse\Support\Utils;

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
            NestedBelongsTo::assertConnectable(
                related: $related,
                qualifiedKey: $qualifiedKey,
                id: $id,
            );

            return;
        }

        $childID = spl_object_id($child);
        $this->relations["{$childID}:{$relation->getForeignKeyName()}"] = $relation;
    }

    protected function assertAll(): void
    {
        /**
         * @var array<string, array{
         *     relation: \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>,
         *     childKeys: array<int, mixed>,
         * }> $children
         */
        $children = [];
        foreach ($this->relations as $relation) {
            $child = $relation->getChild();
            if (! $child->exists) {
                continue;
            }

            $childClass = $child::class;
            $group = "{$childClass}|{$relation->getRelationName()}";
            $children[$group] ??= [
                'relation' => $relation,
                'childKeys' => [],
            ];
            $children[$group]['childKeys'][] = $child->getKey();
        }

        /**
         * @var array<string, array{
         *     related: \Illuminate\Database\Eloquent\Model,
         *     qualifiedKey: string,
         *     ids: array<int, mixed>,
         * }> $targets
         */
        $targets = [];
        foreach ($children as ['relation' => $relation, 'childKeys' => $childKeys]) {
            $foreignKey = $relation->getForeignKeyName();
            $storedChildren = $this->storedChildren($relation, $childKeys);

            if ($relation instanceof MorphTo) {
                $morphType = $relation->getMorphType();
                foreach ($storedChildren->get([$foreignKey, $morphType]) as $storedChild) {
                    $related = $relation->createModelByType($storedChild->{$morphType});
                    $this->addTarget($targets, $related, $related->getQualifiedKeyName(), $storedChild->{$foreignKey});
                }
            } else {
                foreach ($storedChildren->pluck($foreignKey) as $id) {
                    $this->addTarget($targets, $relation->getRelated(), $relation->getQualifiedOwnerKeyName(), $id);
                }
            }
        }

        foreach ($targets as ['related' => $related, 'qualifiedKey' => $qualifiedKey, 'ids' => $ids]) {
            $existingIDs = $related->newQuery()
                ->useWritePdo()
                ->whereIn($qualifiedKey, array_unique($ids))
                ->toBase()
                ->pluck($qualifiedKey)
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            foreach ($ids as $id) {
                if (! in_array((string) $id, $existingIDs, true)) {
                    throw NestedBelongsTo::nonExisting($related, $id);
                }
            }
        }
    }

    /** @param  array<string, array{related: \Illuminate\Database\Eloquent\Model, qualifiedKey: string, ids: array<int, mixed>}>  $targets */
    protected function addTarget(array &$targets, Model $related, string $qualifiedKey, mixed $id): void
    {
        $relatedClass = $related::class;
        $group = "{$relatedClass}|{$qualifiedKey}";
        $targets[$group] ??= [
            'related' => $related,
            'qualifiedKey' => $qualifiedKey,
            'ids' => [],
        ];
        $targets[$group]['ids'][] = $id;
    }

    /**
     * Ignores global scopes of the child except soft deletes, since a scope hiding a child does not make its foreign key valid.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<int, mixed>  $childKeys
     */
    protected function storedChildren(BelongsTo $relation, array $childKeys): QueryBuilder
    {
        $child = $relation->getChild();
        $query = $child->newQueryWithoutScopes()
            ->useWritePdo()
            ->whereKey($childKeys)
            ->whereNotNull($relation->getQualifiedForeignKeyName());

        if (Utils::classUsesTrait($child, SoftDeletes::class)) {
            assert(method_exists($child, 'getQualifiedDeletedAtColumn'));
            $query->whereNull($child->getQualifiedDeletedAtColumn());
        }

        return $query->toBase();
    }
}
