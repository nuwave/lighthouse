<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;

use function Safe\json_encode;
use function Safe\preg_match;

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

        $comparableIDs = self::comparableIDs($relation, $ids);

        $models = self::relatedQuery($relation)
            ->whereKey($ids)
            ->get()
            // An unbracketed orWhere() on the relation may match other models
            ->filter(static fn (Model $related): bool => in_array($related->getKey(), $comparableIDs, true))
            // Duplicate pivot rows return a model more than once
            ->unique();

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

        if (! $relation instanceof BelongsToMany) {
            self::findMany($relation, $ids);

            return;
        }

        // detach() takes values of the related key, not necessarily the primary key
        $relatedKeyName = $relation->getQualifiedRelatedKeyName();
        $comparableIDs = $relation->getRelatedKeyName() === $relation->getRelated()->getKeyName()
            ? self::comparableIDs($relation, $ids)
            : $ids;
        $relatedKeys = self::relatedQuery($relation)
            ->whereIn($relatedKeyName, $ids)
            ->pluck($relatedKeyName)
            ->all();

        $unrelatedIDs = array_intersect_key(
            $ids,
            array_diff($comparableIDs, $relatedKeys),
        );
        if ($unrelatedIDs !== []) {
            throw new Error(self::unrelatedModel($unrelatedIDs));
        }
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

        $comparableID = self::comparableIDs($relation, [$id])[0];
        $scopedModel = self::relatedQuery($relation)
            ->whereKey($id)
            ->get()
            ->first(static fn (Model $related): bool => $related->getKey() === $comparableID);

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

    /**
     * @param  \Illuminate\Database\Eloquent\Relations\Relation<\Illuminate\Database\Eloquent\Model>  $relation
     * @param  array<mixed>  $ids
     *
     * @return array<mixed>
     */
    protected static function comparableIDs(Relation $relation, array $ids): array
    {
        $hasIntegerKey = in_array($relation->getRelated()->getKeyType(), ['int', 'integer'], true);

        return $hasIntegerKey
            ? array_map([self::class, 'integerStringToInt'], $ids)
            : $ids;
    }

    protected static function integerStringToInt(mixed $id): mixed
    {
        return is_string($id) && preg_match('/^-?\d+$/', $id) === 1
            ? (int) $id
            : $id;
    }
}
