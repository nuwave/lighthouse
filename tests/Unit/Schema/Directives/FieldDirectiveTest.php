<?php declare(strict_types=1);

namespace Tests\Unit\Schema\Directives;

use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use Tests\TestCase;
use Tests\Utils\BindsScopedService;
use Tests\Utils\Queries\FooBar;
use Tests\Utils\Types\User\NonRootClassResolver;

final class FieldDirectiveTest extends TestCase
{
    use BindsScopedService;

    public function testAssignsResolverFromCombinedDefinition(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            bar: String! @field(resolver:"Tests\\Utils\\Resolvers\\Foo@bar")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            bar
        }
        GRAPHQL)->assertJson([
            'data' => [
                'bar' => 'foo.bar',
            ],
        ]);
    }

    public function testAssignsResolverWithInvokableClass(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            baz: String! @field(resolver:"Tests\\Utils\\Resolvers\\Foo")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            baz
        }
        GRAPHQL)->assertJson([
            'data' => [
                'baz' => 'foo.baz',
            ],
        ]);
    }

    public function testUsesDefaultFieldNamespace(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            baz: String! @field(resolver: "FooBar")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            baz
        }
        GRAPHQL)->assertJson([
            'data' => [
                'baz' => FooBar::INVOKE_RESULT,
            ],
        ]);
    }

    public function testUsesNonRootParentNamespace(): void
    {
        $this->mockResolver([]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User @mock
        }

        type User {
            foo: String! @field(resolver: "NonRootClassResolver")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                foo
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'foo' => NonRootClassResolver::RESULT,
                ],
            ],
        ]);
    }

    public function testUsesDefaultFieldNamespaceWithCustomMethodName(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            bar: String! @field(resolver: "FooBar@customResolve")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            bar
        }
        GRAPHQL)->assertJson([
            'data' => [
                'bar' => FooBar::CUSTOM_RESOLVE_RESULT,
            ],
        ]);
    }

    public function testResolverUsesScopedServicesOfTheCurrentScope(): void
    {
        $this->bindScopedService();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            number: Int! @field(resolver: "ScopedNumber")
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            number
        }
        GRAPHQL;

        $this->graphQL($query)->assertExactJson(['data' => ['number' => 1]]);
        $schema = $this->app->make(SchemaBuilder::class)->schema();

        // Simulates the next request or job in a long-running process that keeps the schema
        $this->app->forgetScopedInstances();

        $this->graphQL($query)->assertExactJson(['data' => ['number' => 2]]);
        $this->assertSame($schema, $this->app->make(SchemaBuilder::class)->schema());
    }

    public function testThrowsAnErrorWhenNoClassFound(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: String! @field(resolver: "NonExisting")
        }
        GRAPHQL;

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Failed to find class NonExisting in namespaces [Tests\Utils\Queries, Tests\Utils\QueriesSecondary] for directive @field.');
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL);
    }

    public function testThrowsAnErrorWhenClassIsNotInvokable(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            bar: String! @field(resolver: "MissingInvoke")
        }
        GRAPHQL;

        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage("Method '__invoke' does not exist on class 'Tests\Utils\Queries\MissingInvoke'.");
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            bar
        }
        GRAPHQL);
    }
}
