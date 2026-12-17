<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;

class ParentRelationScope
{
    public const UNRELATED_MODEL = 'Cannot modify a model that is not related to the given parent';

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  array<mixed>  $ids
     */
    public static function assertRelated(?Relation $relation, array $ids, ?string $key = null): void
    {
        if (! static::applies($relation)) {
            return;
        }

        $related = $relation->getRelated();
        $column = $related->qualifyColumn($key ?? $related->getKeyName());
        $scoped = static::scopedQuery($relation, $column);

        $unrelatedIDs = [];
        foreach ($ids as $id) {
            $isRelated = (clone $scoped)
                ->where($column, $id)
                ->exists();
            if (! $isRelated) {
                $unrelatedIDs[] = $id;
            }
        }

        static::throwIfAny($unrelatedIDs);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    public static function query(?Relation $relation, Model $model): Builder
    {
        if (! static::applies($relation)) {
            return $model->newQuery();
        }

        return static::scopedQuery(
            $relation,
            $model->qualifyColumn($model->getKeyName()),
        );
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  array<string, mixed>  $columns
     */
    public static function assertNoMatchOutside(?Relation $relation, Model $model, array $columns): void
    {
        if (! static::applies($relation)) {
            return;
        }

        $matchesOutside = $model->newQuery()
            ->where($columns)
            ->exists();
        if ($matchesOutside) {
            static::throwUnrelated(array_values($columns));
        }
    }

    /** @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation */
    public static function assertIdUnused(?Relation $relation, Model $model, mixed $id): void
    {
        if (! static::applies($relation)) {
            return;
        }

        $existsAnywhere = $model->newQueryWithoutScopes()
            ->whereKey($id)
            ->exists();
        if ($existsAnywhere) {
            static::throwUnrelated([$id]);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     *
     * @phpstan-assert-if-true \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model> $relation
     */
    protected static function applies(?Relation $relation): bool
    {
        return $relation !== null
            && ! $relation instanceof BelongsTo
            // TODO remove the config check with v7
            && config('lighthouse.nested_mutations_scope_to_parent');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected static function scopedQuery(Relation $relation, string $column): Builder
    {
        // The subquery keeps a custom select(), an unbracketed orWhere() and pivot duplicates to itself
        $relatedKeys = (clone $relation)->select($column);

        return $relation->getRelated()
            ->newQueryWithoutScopes()
            ->whereIn($column, $relatedKeys);
    }

    /** @param  array<mixed>  $values */
    protected static function throwIfAny(array $values): void
    {
        if ($values !== []) {
            static::throwUnrelated($values);
        }
    }

    /** @param  array<mixed>  $values */
    protected static function throwUnrelated(array $values): void
    {
        $valueList = implode(', ', array_map('strval', $values));

        throw new Error(self::UNRELATED_MODEL . ": {$valueList}.");
    }
}
