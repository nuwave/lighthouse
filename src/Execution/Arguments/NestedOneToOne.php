<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Nuwave\Lighthouse\Support\Contracts\ArgResolver;

class NestedOneToOne implements ArgResolver
{
    public function __construct(
        protected string $relationName,
    ) {}

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  ArgumentSet  $args
     */
    public function __invoke($model, $args): void
    {
        $relation = $model->{$this->relationName}();
        assert($relation instanceof HasOne || $relation instanceof MorphOne);

        if ($args->has('create')) {
            if ($relation->exists()) {
                $relatedClass = class_basename($relation->getRelated());
                $parentClass = class_basename($model);

                throw new Error("Cannot create a related model: a {$relatedClass} already exists for this {$parentClass}. Use upsert to modify the existing model.");
            }

            $saveModel = new ResolveNested(new SaveModel($relation));

            $saveModel($relation->make(), $args->arguments['create']->value);
        }

        if ($args->has('update')) {
            $updateModel = new ResolveNested(new UpdateModel(new SaveModel($relation)));

            $updateModel($relation->make(), $args->arguments['update']->value);
        }

        if ($args->has('upsert')) {
            $upsertModel = new ResolveNested(new UpsertModel(new SaveModel($relation)));

            $upsertArgs = $args->arguments['upsert']->value;
            assert($upsertArgs instanceof ArgumentSet);

            $upsertModel(
                $this->carriesID($relation->getRelated(), $upsertArgs)
                    ? $relation->make()
                    : $relation->first() ?? $relation->make(),
                $upsertArgs,
            );
        }

        if ($args->has('delete')) {
            $relation->getRelated()::destroy(
                $args->arguments['delete']->toPlain(),
            );
        }
    }

    protected function carriesID(Model $related, ArgumentSet $args): bool
    {
        foreach (['id', $related->getKeyName()] as $key) {
            if (isset($args->arguments[$key]) && $args->arguments[$key]->value) {
                return true;
            }
        }

        return false;
    }
}
