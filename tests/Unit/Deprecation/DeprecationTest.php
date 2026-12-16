<?php declare(strict_types=1);

namespace Tests\Unit\Deprecation;

use GraphQL\Type\Definition\Directive;
use GraphQL\Validator\DocumentValidator;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Nuwave\Lighthouse\Deprecation\DeprecatedUsage;
use Nuwave\Lighthouse\Deprecation\DetectDeprecatedUsage;
use Nuwave\Lighthouse\Execution\CacheableValidationRulesProvider;
use Nuwave\Lighthouse\Support\Contracts\ProvidesValidationRules;
use Tests\TestCase;
use Tests\Utils\Queries\Foo;

final class DeprecationTest extends TestCase
{
    /** @var array<string, DeprecatedUsage> */
    protected array $deprecations = [];

    protected function setUp(): void
    {
        parent::setUp();

        DetectDeprecatedUsage::handle(function (array $deprecations): void {
            $this->deprecations = $deprecations;
        });
    }

    protected function tearDown(): void
    {
        DocumentValidator::removeRule(new DetectDeprecatedUsage(static function (): void {}));

        parent::tearDown();
    }

    public function testDetectsDeprecatedFields(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $deprecatedUsage = $this->deprecations['Query.foo'];
        $this->assertSame(1, $deprecatedUsage->count);
        $this->assertSame(Directive::DEFAULT_DEPRECATION_REASON, $deprecatedUsage->reason);
    }

    public function testDetectsDeprecatedFieldsWhenValidationIsCached(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', false);
        $config->set('lighthouse.validation_cache.enable', true);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $this->graphQL($query)->assertGraphQLErrorFree();
        $this->deprecations = [];
        $this->graphQL($query)->assertGraphQLErrorFree();

        $this->assertArrayHasKey('Query.foo', $this->deprecations);
    }

    public function testDetectsDeprecatedFieldsInInvalidQueries(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
            missing
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot query field "missing" on type "Query".');

        $this->assertArrayHasKey('Query.foo', $this->deprecations);
    }

    public function testDetectsDeprecatedFieldsWithProviderEnablingAllValidationRules(): void
    {
        $this->app->bind(ProvidesValidationRules::class, static fn (Container $app): CacheableValidationRulesProvider => new class($app->make(ConfigRepository::class)) extends CacheableValidationRulesProvider {
            public function validationRules(): ?array
            {
                return null;
            }
        });

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->assertArrayHasKey('Query.foo', $this->deprecations);
    }

    public function testDetectsDeprecatedFieldWithReason(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated(reason: "bar")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $deprecatedUsage = $this->deprecations['Query.foo'];
        $this->assertSame(1, $deprecatedUsage->count);
        $this->assertSame('bar', $deprecatedUsage->reason);
    }

    public function testDetectsDeprecatedFieldsMultipleTimes(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @deprecated
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
            bar: foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
                'bar' => Foo::THE_ANSWER,
            ],
        ]);

        $deprecatedUsage = $this->deprecations['Query.foo'];
        $this->assertSame(2, $deprecatedUsage->count);
        $this->assertSame(Directive::DEFAULT_DEPRECATION_REASON, $deprecatedUsage->reason);
    }

    public function testDetectsDeprecatedEnumValueUsage(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        enum Foo {
            A
            B @deprecated
        }

        type Query {
            foo(foo: Foo): Int
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo(foo: B)
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $deprecatedUsage = $this->deprecations['Foo.B'];
        $this->assertSame(1, $deprecatedUsage->count);
        $this->assertSame(Directive::DEFAULT_DEPRECATION_REASON, $deprecatedUsage->reason);
    }

    /** @return never */
    public function testDetectsDeprecatedEnumValueUsageInVariables(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        enum Foo {
            A
            B @deprecated
        }

        type Query {
            foo(foo: Foo): Int
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($foo: Foo!) {
            foo(foo: $foo)
        }
        GRAPHQL, [
            'foo' => 'B',
        ])->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->markTestIncomplete('Not implemented yet');
    }

    /** @return never */
    public function testDetectsDeprecatedEnumValueUsageInResults(): void
    {
        $this->mockResolver('B');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        enum Foo {
            A
            B @deprecated
        }

        type Query {
            foo: Foo @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => 'B',
            ],
        ]);

        $this->markTestIncomplete('Not implemented yet');
    }
}
