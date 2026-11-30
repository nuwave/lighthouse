<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;

use function Safe\json_encode;

class ParentRelationScope
{
    public const UNRELATED_MODEL = 'Cannot modify a model that is not related to the given parent';

    /** @param  array<mixed>  $values */
    public static function unrelatedModel(array $values): string
    {
        $valueList = implode(
            ', ',
            array_map(
                static fn (mixed $value): mixed => is_scalar($value) ? $value : json_encode($value),
                $values,
            ),
        );

        return self::UNRELATED_MODEL . ": {$valueList}.";
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     *
     * @phpstan-assert-if-true =\Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model> $relation
     */
    public static function applies(?Relation $relation): bool
    {
        return $relation !== null
            // BelongsTo update and upsert associate unrelated models by design
            && ! $relation instanceof BelongsTo
            // TODO remove the config check with v7
            && config('lighthouse.nested_mutations_scope_to_parent');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  int|string  $id
     */
    public static function findOrFail(?Relation $relation, Model $model, mixed $id): Model
    {
        if (! self::applies($relation)) {
            return $model->newQuery()
                ->findOrFail($id);
        }

        return self::findMany($relation, [$id])
            ->firstOrFail();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<mixed>  $ids
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \Illuminate\Database\Eloquent\Model>
     */
    public static function findMany(Relation $relation, array $ids): EloquentCollection
    {
        if (! self::applies($relation)) {
            $related = $relation->getRelated();

            return $related->whereIn($related->getKeyName(), $ids)
                ->get();
        }

        // Duplicate pivot rows return a model more than once
        $models = self::relatedQuery($relation)
            ->whereKey($ids)
            ->get()
            ->unique();

        $hasIntegerKey = in_array($relation->getRelated()->getKeyType(), ['int', 'integer'], true);
        $comparableIDs = $hasIntegerKey
            ? array_map([self::class, 'digitsToInt'], $ids)
            : $ids;
        $unrelatedIDs = array_intersect_key(
            $ids,
            array_diff($comparableIDs, $models->modelKeys()),
        );
        if ($unrelatedIDs !== []) {
            throw new Error(self::unrelatedModel($unrelatedIDs));
        }

        return $models;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<mixed>  $ids
     */
    public static function assertRelated(Relation $relation, array $ids): void
    {
        if (! self::applies($relation)) {
            return;
        }

        self::findMany($relation, $ids);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<mixed>  $ids
     */
    public static function delete(Relation $relation, array $ids): void
    {
        if (! self::applies($relation)) {
            if ($relation instanceof BelongsToMany) {
                $relation->detach($ids);
            }

            $relation->getRelated()::destroy($ids);

            return;
        }

        $models = self::findMany($relation, $ids);

        if ($relation instanceof BelongsToMany) {
            $relation->detach($ids);
        }

        foreach ($models as $model) {
            $model->delete();
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  int|string  $id
     */
    public static function findForUpsert(?Relation $relation, Model $model, mixed $id): ?Model
    {
        if (! self::applies($relation)) {
            return $model->newQuery()
                ->find($id);
        }

        $scopedModel = self::relatedQuery($relation)
            ->whereKey($id)
            ->first();

        if (
            $scopedModel === null
            && $model->newQueryWithoutScopes()
                ->whereKey($id)
                ->exists()
        ) {
            throw new Error(self::unrelatedModel([$id]));
        }

        return $scopedModel;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>|null  $relation
     * @param  array<string, mixed>  $columns
     */
    public static function firstForUpsert(?Relation $relation, Model $model, array $columns): ?Model
    {
        if (! self::applies($relation)) {
            return $model->newQuery()
                ->firstWhere($columns);
        }

        $qualifiedColumns = [];
        foreach ($columns as $column => $value) {
            $qualifiedColumns[$model->qualifyColumn($column)] = $value;
        }

        $scopedModel = self::relatedQuery($relation)
            ->where($qualifiedColumns)
            ->first();

        if (
            $scopedModel === null
            && $model->newQuery()
                ->where($columns)
                ->exists()
        ) {
            throw new Error(self::unrelatedModel($columns));
        }

        return $scopedModel;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     *
     * @return \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>
     */
    protected static function relatedQuery(Relation $relation): Relation
    {
        // A custom select() on the relation may omit the related key
        return (clone $relation)
            ->select(
                $relation->getRelated()->qualifyColumn('*'),
            );
    }

    protected static function digitsToInt(mixed $id): mixed
    {
        return is_string($id) && ctype_digit($id)
            ? (int) $id
            : $id;
    }
}
