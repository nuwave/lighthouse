<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\Arguments;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Nuwave\Lighthouse\Support\Contracts\ArgResolver;

class NestedMorphTo implements ArgResolver
{
    public function __construct(
        /** @var \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model>  $relation */
        protected MorphTo $relation,
    ) {}

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  ArgumentSet  $args
     */
    public function __invoke($model, $args): void
    {
        // TODO implement create and update once we figure out how to do polymorphic input types https://github.com/nuwave/lighthouse/issues/900

        if ($args->has('connect')) {
            $connectArgs = $args->arguments['connect']->value;
            $connectArgsArguments = $connectArgs->arguments;

            Container::getInstance()
                ->make(PendingConnects::class)
                ->connectMorphTo(
                    relation: $this->relation,
                    morphType: $connectArgsArguments['type']->value,
                    id: $connectArgsArguments['id']->value,
                );
        }

        NestedBelongsTo::disconnectOrDelete($this->relation, $args);
    }
}
