<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Execution\ModelsLoader;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Extracts the count attribute as stored, without accessors or casts.
 */
class RawCountModelsLoader implements ModelsLoader
{
    public function __construct(
        protected string $relation,
        protected \Closure $decorateBuilder,
    ) {}

    public function load(EloquentCollection $parents): void
    {
        $parents->loadCount([$this->relation => $this->decorateBuilder]);
    }

    public function extract(Model $model): mixed
    {
        return $model->getAttributes()[CountModelsLoader::countAttributeName($this->relation)];
    }
}
