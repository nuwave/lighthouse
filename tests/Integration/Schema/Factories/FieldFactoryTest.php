<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Factories;

use Tests\TestCase;
use Tests\Utils\Directives\GlobalFieldMiddlewareDirective;

final class FieldFactoryTest extends TestCase
{
    public function testHydratesGlobalFieldMiddleware(): void
    {
        config(['lighthouse.field_middleware' => [
            GlobalFieldMiddlewareDirective::class,
        ]]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Boolean
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => true,
            ],
        ]);
    }
}
