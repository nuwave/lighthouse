<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Nuwave\Lighthouse\Support\Contracts\ArgResolver;
use Nuwave\Lighthouse\Support\Contracts\PreSaveArgumentsAware;

class UpdateModel implements ArgResolver, PreSaveArgumentsAware
{
    use DelegatesPreSaveArguments;

    public const MISSING_PRIMARY_KEY_FOR_UPDATE = 'Missing primary key for update.';

    public const CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE = 'Cannot change primary key for update.';

    /** @var callable|\Nuwave\Lighthouse\Support\Contracts\ArgResolver */
    protected $previous;

    /** @param  callable|\Nuwave\Lighthouse\Support\Contracts\ArgResolver  $previous */
    public function __construct(callable $previous)
    {
        $this->previous = $previous;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  ArgumentSet  $args
     */
    public function __invoke($model, $args): mixed
    {
        $keyName = $model->getKeyName();

        $id = Arr::pull($args->arguments, 'id');
        $key = $keyName !== 'id'
            ? Arr::pull($args->arguments, $keyName)
            : null;

        if ($id !== null && $key !== null && ! $this->samePrimaryKey($id->value, $key->value)) {
            throw new Error(self::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);
        }

        $identifyingArgument = $id ?? $key
            ?? throw new Error(self::MISSING_PRIMARY_KEY_FOR_UPDATE);

        $model = $model->newQuery()->findOrFail($identifyingArgument->value);

        if ($id !== null && $key !== null) {
            assert($model instanceof Model);

            if (! $this->samePrimaryKey($key->value, $model->getKey())) {
                throw new Error(self::CANNOT_CHANGE_PRIMARY_KEY_FOR_UPDATE);
            }
        }

        return ($this->previous)($model, $args);
    }

    protected function samePrimaryKey(mixed $a, mixed $b): bool
    {
        if (
            (is_int($a) || is_string($a) || $a instanceof \Stringable)
            && (is_int($b) || is_string($b) || $b instanceof \Stringable)
        ) {
            return (string) $a === (string) $b;
        }

        return $a === $b;
    }
}
