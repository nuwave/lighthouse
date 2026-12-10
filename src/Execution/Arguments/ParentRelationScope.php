<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;

class ParentRelationScope
{
    public const UNRELATED_MODEL = 'Cannot modify a model that is not related to the given parent.';

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  array<mixed>  $ids
     */
    public static function assertRelated(?Relation $relation, array $ids, ?string $key = null): void
    {
        if (! self::applies($relation)) {
            return;
        }

        $related = $relation->getRelated();
        $column = $related->qualifyColumn($key ?? $related->getKeyName());

        // The database compares, so IDs are not cast in PHP
        $relatedCount = self::restrictToRelation($related->newQueryWithoutScopes(), $relation, $column)
            ->whereIn($column, $ids)
            ->count();

        if ($relatedCount !== count(array_unique($ids))) {
            throw new Error(self::UNRELATED_MODEL);
        }
    }

    /**
     * Throw if the query finds a model, which can only be one outside of the relation.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public static function assertNoModel(?Relation $relation, Builder $query): void
    {
        if (self::applies($relation) && $query->exists()) {
            throw new Error(self::UNRELATED_MODEL);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function query(?Relation $relation, Model $model): Builder
    {
        if (! self::applies($relation)) {
            return $model->newQuery();
        }

        $related = $relation->getRelated();

        return self::restrictToRelation(
            $related->newQuery(),
            $relation,
            $related->qualifyColumn($related->getKeyName()),
        );
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     *
     * @phpstan-assert-if-true \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model> $relation
     */
    protected static function applies(?Relation $relation): bool
    {
        return $relation !== null
            // BelongsTo update and upsert associate unrelated models by design
            && ! $relation instanceof BelongsTo
            // TODO remove the config check with v7
            && config('lighthouse.nested_mutations_scope_to_parent');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected static function restrictToRelation(Builder $query, Relation $relation, string $column): Builder
    {
        // A subquery keeps the select(), orWhere() and duplicate pivot rows of the relation to itself
        $relatedColumns = (clone $relation)
            ->select($column)
            ->toBase()
            // first() leaves a limit on the relation, which MySQL rejects in subqueries
            ->limit(null);

        return $query->whereIn($column, $relatedColumns);
    }
}
