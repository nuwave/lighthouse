<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Nuwave\Lighthouse\Exceptions\DefinitionException;

class ConnectTarget
{
    public function __construct(
        public Model $related,
        public string $qualifiedKey,
    ) {}

    /** @param  \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation */
    public static function ofBelongsTo(BelongsTo $relation): self
    {
        return new self(
            related: $relation->getRelated(),
            qualifiedKey: $relation->getQualifiedOwnerKeyName(),
        );
    }

    /**
     * Falls back to the connection of the child, unlike `MorphTo::createModelByType()`, which takes that of the type the relation was built for.
     *
     * @param  \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation
     */
    public static function ofMorphTo(MorphTo $relation, mixed $morphType): self
    {
        $morphTypeValue = static::morphTypeValue($morphType);
        $class = Model::getActualClassNameForMorph($morphTypeValue);
        if (! is_subclass_of($class, Model::class)) {
            throw new Error(self::morphTypeIsNotModel($morphTypeValue));
        }

        $related = new $class();

        if ($related->getConnectionName() === null) {
            $related->setConnection($relation->getChild()->getConnectionName());
        }

        return new self(
            related: $related,
            qualifiedKey: $related->getQualifiedKeyName(),
        );
    }

    public static function morphTypeIsNotModel(string $morphType): string
    {
        return "The morph type {$morphType} does not resolve to a model class.";
    }

    protected static function morphTypeValue(mixed $morphType): string
    {
        if (PHP_VERSION_ID >= 80100) {
            if ($morphType instanceof \BackedEnum) {
                $value = $morphType->value;
                if (! is_string($value)) {
                    $enumClass = $morphType::class;
                    throw new DefinitionException("Enum {$enumClass} must be string backed.");
                }

                return $value;
            }

            if ($morphType instanceof \UnitEnum) {
                return $morphType->name;
            }
        }

        return (string) $morphType;
    }

    public function group(): string
    {
        return $this->related::class . "|{$this->qualifiedKey}";
    }

    public function isOn(ConnectionInterface $connection): bool
    {
        return $this->related->getConnection() === $connection;
    }

    /** @param  array<int, mixed>  $ids */
    public function assertAllExist(array $ids): void
    {
        $existingIDs = $this->query()
            ->whereIn($this->qualifiedKey, $ids)
            ->toBase()
            ->select($this->qualifiedKey)
            ->pluck($this->qualifiedKey)
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        foreach ($ids as $id) {
            // The database may consider keys equal that differ in PHP, e.g. by letter case.
            if (! in_array((string) $id, $existingIDs, true)) {
                $this->assertExists($id);
            }
        }
    }

    public function assertExists(mixed $id): void
    {
        $exists = $this->query()
            ->where($this->qualifiedKey, $id)
            ->exists();
        if (! $exists) {
            $relatedClass = class_basename($this->related);
            throw new Error("Cannot connect non-existing {$relatedClass} {$id}.");
        }
    }

    /** @return \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> */
    protected function query(): EloquentBuilder
    {
        return $this->related
            ->newQuery()
            ->useWritePdo();
    }
}
