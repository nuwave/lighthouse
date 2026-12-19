<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Utils;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection as BaseCollection;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Utilities for working with Eloquent model primary keys.
 */
class ModelKey
{
    /** Create a model key that concatenates the model's fully-qualified class name and key or composite key. */
    public static function build(Model $model): string
    {
        return implode(
            ':',
            array_merge(
                [$model::class],
                // Might be one or more keys
                (array) $model->getKey(),
            ),
        );
    }

    /** Determine whether the model uses an integer primary key type. */
    public static function hasIntegerKey(Model $model): bool
    {
        return in_array($model->getKeyType(), ['int', 'integer'], true);
    }

    /** Determine whether the given column name refers to the model's primary key. */
    public static function isPrimaryKeyColumn(Model $model, string $column): bool
    {
        $keyName = $model->getKeyName();
        // @phpstan-ignore function.alreadyNarrowedType (composite-key models may override $primaryKey as an array)
        if (! is_string($keyName)) {
            return false;
        }

        return $column === $keyName || $column === $model->getQualifiedKeyName();
    }

    /** Determine whether the given scalar value is a valid primary key for the model. */
    public static function isValid(Model $model, mixed $value): bool
    {
        if (! self::hasIntegerKey($model)) {
            return true;
        }

        return self::isValidIntegerKey($value);
    }

    /**
     * Filter a list of IDs down to those that are valid primary keys for the model.
     *
     * @param  array<mixed>|\Illuminate\Contracts\Support\Arrayable<array-key, mixed>  $ids
     *
     * @return array<int, mixed>
     */
    public static function filterValid(Model $model, array|Arrayable $ids): array
    {
        $items = self::extractList($ids);

        if (! self::hasIntegerKey($model)) {
            return array_values($items);
        }

        return self::filterValidIntegerKeys($items);
    }

    /**
     * Destroy models by primary key(s), guarding integer keys against non-numeric values.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<array-key, \Illuminate\Database\Eloquent\Model>|\Illuminate\Support\Collection<array-key, mixed>|array<mixed>|int|string|null  $ids
     */
    public static function destroy(Model $model, mixed $ids): int
    {
        if ($ids instanceof EloquentCollection) {
            $ids = $ids->modelKeys();
        } elseif ($ids instanceof BaseCollection) {
            $ids = $ids->all();
        } elseif (! is_array($ids)) {
            $ids = $ids === null ? [] : [$ids];
        }

        $validIds = self::filterValid($model, $ids);
        if ($validIds === []) {
            return 0;
        }

        return $model::destroy($validIds);
    }

    /**
     * Add a primary key constraint to the builder, guarding integer keys against non-numeric values.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<TModel>
     */
    public static function whereKey(EloquentBuilder $builder, mixed $value): EloquentBuilder
    {
        if ($value instanceof Model) {
            $value = $value->getKey();
        }

        $model = $builder->getModel();

        if (is_array($value) || $value instanceof Arrayable) {
            if (! self::hasIntegerKey($model)) {
                return $builder->whereKey($value);
            }

            $validIds = self::filterValidIntegerKeys(self::extractList($value));

            return $builder->whereKey($validIds);
        }

        if ($value === null || self::isValid($model, $value)) {
            return $builder->whereKey($value);
        }

        return $builder->whereKey([]);
    }

    /**
     * Find a model or models by primary key, guarding integer keys against non-numeric values.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $builder
     *
     * @return ($id is \Illuminate\Database\Eloquent\Model ? TModel|null : ($id is (\Illuminate\Contracts\Support\Arrayable<array-key, mixed>|array<mixed>) ? \Illuminate\Database\Eloquent\Collection<int, TModel> : TModel|null))
     */
    public static function find(EloquentBuilder $builder, mixed $id): Model|EloquentCollection|null
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        $model = $builder->getModel();

        if (is_array($id) || $id instanceof Arrayable) {
            if (! self::hasIntegerKey($model)) {
                return $builder->find($id);
            }

            $ids = self::extractList($id);
            $validIds = self::filterValidIntegerKeys($ids);
            if ($validIds === []) {
                return $builder->findMany([]); // @phpstan-ignore return.type (Larastan 2.x returns Collection<int, Model>)
            }

            return $builder->findMany($validIds); // @phpstan-ignore return.type (Larastan 2.x returns Collection<int, Model>)
        }

        if (! self::isValid($model, $id)) {
            return null;
        }

        return $builder->find($id);
    }

    /**
     * Find a model or models by primary key or throw ModelNotFoundException, guarding integer keys against non-numeric values.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Builder<TModel>  $builder
     *
     * @return ($id is \Illuminate\Database\Eloquent\Model ? TModel : ($id is (\Illuminate\Contracts\Support\Arrayable<array-key, mixed>|array<mixed>) ? \Illuminate\Database\Eloquent\Collection<int, TModel> : TModel))
     */
    public static function findOrFail(EloquentBuilder $builder, mixed $id): Model|EloquentCollection
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        $model = $builder->getModel();

        if (is_array($id) || $id instanceof Arrayable) {
            if (! self::hasIntegerKey($model)) {
                return $builder->findOrFail($id);
            }

            $ids = self::extractList($id);
            $validIds = self::filterValidIntegerKeys($ids);
            if (count($validIds) === count($ids)) {
                return $builder->findOrFail($ids); // @phpstan-ignore return.type (Larastan 2.x returns Collection<int, Model>)
            }

            $result = $builder->findMany($validIds);
            $foundKeys = [];
            foreach ($result->modelKeys() as $foundKey) {
                $foundKeys[$foundKey] = true;
            }

            $missing = [];
            foreach ($ids as $key => $value) {
                $normalizedKey = self::normalizeIntegerKey($value);
                if ($normalizedKey === null || ! isset($foundKeys[$normalizedKey])) {
                    $missing[$key] = $value;
                }
            }

            throw (new ModelNotFoundException())->setModel($model::class, $missing);
        }

        if (! self::isValid($model, $id)) {
            throw (new ModelNotFoundException())->setModel($model::class, $id);
        }

        return $builder->findOrFail($id);
    }

    /**
     * Extract a plain array of keys from an array, Eloquent collection, or Arrayable.
     *
     * @param  array<mixed>|\Illuminate\Contracts\Support\Arrayable<array-key, mixed>  $values
     *
     * @return array<mixed>
     */
    private static function extractList(array|Arrayable $values): array
    {
        if ($values instanceof EloquentCollection) {
            return $values->modelKeys();
        }

        return $values instanceof Arrayable ? $values->toArray() : $values;
    }

    /** Check whether a value can be safely bound to an integer primary key column. */
    private static function isValidIntegerKey(mixed $value): bool
    {
        return self::normalizeIntegerKey($value) !== null;
    }

    /** Convert a valid integer key value to int, or return null if invalid. */
    private static function normalizeIntegerKey(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if ($value instanceof \BackedEnum) {
            return is_int($value->value) ? $value->value : null;
        }

        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/\A[+-]?\d+\z/', $value) !== 1) {
            return null;
        }

        // Strip leading zeros (e.g. "01" -> "1", "-007" -> "-7") because FILTER_VALIDATE_INT
        // rejects leading zeros while MySQL and PostgreSQL accept them as integers.
        $normalized = preg_replace('/\A([+-]?)0+(?=\d)/', '$1', $value);
        $intValue = filter_var($normalized, FILTER_VALIDATE_INT);

        return is_int($intValue) ? $intValue : null;
    }

    /**
     * @param  array<mixed>  $ids
     *
     * @return array<int, int>
     */
    private static function filterValidIntegerKeys(array $ids): array
    {
        $valid = [];
        foreach ($ids as $id) {
            $intValue = self::normalizeIntegerKey($id);
            if ($intValue !== null) {
                $valid[] = $intValue;
            }
        }

        return $valid;
    }
}
