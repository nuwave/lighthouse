<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\ModelsLoader;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

class SimpleModelsLoader implements ModelsLoader
{
    public function __construct(
        protected string $relation,
        protected \Closure $decorateBuilder,
    ) {}

    public function load(EloquentCollection $parents): void
    {
        $parents->loadMissing([$this->relation => $this->decorateBuilder]);
    }

    public function extract(Model $model): mixed
    {
        // We only return the first level of relations for now.
        // They hold the nested relations in case they are needed.
        return $model->getRelation(self::firstRelation($this->relation));
    }

    /** Dot notation may be used to eager load nested relations. */
    public static function firstRelation(string $relation): string
    {
        return explode('.', $relation)[0];
    }
}
