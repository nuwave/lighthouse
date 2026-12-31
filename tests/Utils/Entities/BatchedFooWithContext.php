<?php declare(strict_types=1);

namespace Tests\Utils\Entities;

use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Federation\BatchedEntityResolver;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class BatchedFooWithContext implements BatchedEntityResolver
{
    public function __invoke(array $representations, ?GraphQLContext $context = null, ?ResolveInfo $resolveInfo = null): iterable
    {
        foreach ($representations as $hash => $representation) {
            yield $hash => $representation + [
                'header' => $context?->request()?->header('X-Foo'),
                'selection' => array_keys($resolveInfo?->getFieldSelection() ?? []),
            ];
        }
    }
}
