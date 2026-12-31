<?php declare(strict_types=1);

namespace Tests\Utils\Entities;

use Nuwave\Lighthouse\Execution\ResolveInfo;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class FooWithContext
{
    /**
     * @param  array<string, mixed>  $representation
     *
     * @return array<string, mixed>
     */
    public function __invoke(array $representation, GraphQLContext $context, ResolveInfo $resolveInfo): array
    {
        return $representation + [
            'header' => $context->request()?->header('X-Foo'),
            'selection' => array_keys($resolveInfo->getFieldSelection()),
        ];
    }
}
