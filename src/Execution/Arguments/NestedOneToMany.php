<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Nuwave\Lighthouse\Support\Contracts\ArgResolver;

class NestedOneToMany implements ArgResolver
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
        assert($relation instanceof HasMany || $relation instanceof MorphMany);

        if ($args->has('create')) {
            $saveModel = new ResolveNested(new SaveModel($relation));

            foreach ($args->arguments['create']->value as $childArgs) {
                $saveModel($relation->make(), $childArgs);
            }
        }

        if ($args->has('update')) {
            $updateModel = new ResolveNested(
                new UpdateModel(
                    new SaveModel($relation),
                    parentRelation: $relation,
                ),
            );

            foreach ($args->arguments['update']->value as $childArgs) {
                $updateModel($relation->make(), $childArgs);
            }
        }

        if ($args->has('upsert')) {
            $upsertModel = new ResolveNested(
                new UpsertModel(
                    new SaveModel($relation),
                    parentRelation: $relation,
                ),
            );

            foreach ($args->arguments['upsert']->value as $childArgs) {
                $upsertModel($relation->make(), $childArgs);
            }
        }

        if ($args->has('connect')) {
            $children = $relation
                ->make()
                ->whereIn(
                    $relation->make()->getKeyName(),
                    $args->arguments['connect']->value,
                )
                ->get();
            $relation->saveMany($children);
        }

        if ($args->has('disconnect')) {
            ParentRelationScope::assertRelated($relation, Arr::wrap($args->arguments['disconnect']->value));

            $children = $relation
                ->make()
                ->whereIn(
                    $relation->make()->getKeyName(),
                    $args->arguments['disconnect']->value,
                )
                ->get();
            foreach ($children as $child) {
                $child->setAttribute($relation->getForeignKeyName(), null);
                $child->save();
            }
        }

        if ($args->has('delete')) {
            $ids = $args->arguments['delete']->toPlain();

            ParentRelationScope::assertRelated($relation, Arr::wrap($ids));

            $relation->getRelated()::destroy($ids);
        }
    }
}
