<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use GraphQL\Error\Error;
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
            $upsertArgs = $args->arguments['upsert']->value;
            assert($upsertArgs instanceof ArgumentSet);

            $existingModel = $relation->first();
            if ($existingModel !== null) {
                [, $regularUpsertArgs] = ArgPartitioner::nestedArgResolvers($upsertArgs, $existingModel);
                $id = $this->upsertID($regularUpsertArgs, $existingModel->getKeyName());
                $existingKey = $existingModel->getKey();
                if ($id !== null
                    && (string) $id !== (string) $existingKey
                    && ! (clone $relation)->whereKey($id)->exists()
                ) {
                    $relatedClass = class_basename($existingModel);
                    $parentClass = class_basename($model);

                    throw new Error("Cannot upsert a related model: the {$relatedClass} of this {$parentClass} has ID {$existingKey}, not {$id}. Use its ID to modify it, or delete it in a separate mutation first.");
                }
            }

            $upsertModel = new ResolveNested(new UpsertModel(new SaveModel($relation)));

            $upsertModel($existingModel ?? $relation->make(), $upsertArgs);
        }

        if ($args->has('delete')) {
            $relation->getRelated()::destroy(
                $args->arguments['delete']->toPlain(),
            );
        }
    }

    /** @return mixed The value of the ID or null */
    protected function upsertID(ArgumentSet $args, string $keyName): mixed
    {
        foreach (['id', $keyName] as $key) {
            $id = $args->arguments[$key]->value ?? null;
            if ($id) {
                return $id;
            }
        }

        return null;
    }
}
