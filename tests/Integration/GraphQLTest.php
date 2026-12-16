<?php declare(strict_types=1);

namespace Tests\Integration;

use GraphQL\Validator\Rules\DisableIntrospection;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Nuwave\Lighthouse\Events\EndExecution;
use Nuwave\Lighthouse\Events\ManipulateResult;
use Nuwave\Lighthouse\Support\Contracts\ProvidesCacheableValidationRules;
use Nuwave\Lighthouse\Support\Contracts\ProvidesValidationRules;
use Tests\TestCase;
use Tests\Utils\Queries\Bar;
use Tests\Utils\Queries\Foo;

final class GraphQLTest extends TestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Query {
        foo: Int
        bar: String
    }
    GRAPHQL;

    public function testResolvesQueryViaPostRequest(): void
    {
        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                foo
            }
            GRAPHQL)
            ->assertGraphQLErrorFree()
            ->assertExactJson([
                'data' => [
                    'foo' => Foo::THE_ANSWER,
                ],
            ]);
    }

    public function testResolvesQueryViaGetRequest(): void
    {
        $this
            ->getJson(
                'graphql?'
                . http_build_query(
                    [
                        'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                        {
                            foo
                        }
                        GRAPHQL,
                    ],
                ),
            )
            ->assertExactJson([
                'data' => [
                    'foo' => Foo::THE_ANSWER,
                ],
            ]);
    }

    public function testResolvesNamedOperation(): void
    {
        $this
            ->postGraphQL([
                'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                    query Foo {
                        foo
                    }
                    query Bar {
                        bar
                    }
                GRAPHQL,
                'operationName' => 'Bar',
            ])
            ->assertExactJson([
                'data' => [
                    'bar' => Bar::RESULT,
                ],
            ]);
    }

    public function testResolveBatchedQueries(): void
    {
        $this
            ->postGraphQL([
                [
                    'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                        {
                            foo
                        }
                    GRAPHQL,
                ],
                [
                    'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                        {
                            bar
                        }
                    GRAPHQL,
                ],
            ])
            ->assertExactJson([
                [
                    'data' => [
                        'foo' => Foo::THE_ANSWER,
                    ],
                ],
                [
                    'data' => [
                        'bar' => Bar::RESULT,
                    ],
                ],
            ]);
    }

    public function testRunsCacheableValidationRulesOfCustomProvider(): void
    {
        $this->app->bind(ProvidesValidationRules::class, static fn (): ProvidesCacheableValidationRules => new class implements ProvidesCacheableValidationRules {
            public function cacheableValidationRules(): array
            {
                return [
                    DisableIntrospection::class => new DisableIntrospection(DisableIntrospection::ENABLED),
                ];
            }

            /** @return array<string, \GraphQL\Validator\Rules\ValidationRule> */
            public function validationRules(): array
            {
                return [];
            }
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            __schema {
                queryType {
                    name
                }
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(DisableIntrospection::introspectionDisabledMessage());
    }

    public function testFinalizesResultOfQueryRejectedByCacheableValidationRules(): void
    {
        $eventsDispatcher = $this->app->make(EventsDispatcher::class);

        $manipulateResult = null;
        $eventsDispatcher->listen(ManipulateResult::class, static function (ManipulateResult $event) use (&$manipulateResult): void {
            $manipulateResult = $event;
        });

        $endExecution = null;
        $eventsDispatcher->listen(EndExecution::class, static function (EndExecution $event) use (&$endExecution): void {
            $endExecution = $event;
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            missing
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot query field "missing" on type "Query".');

        $this->assertInstanceOf(ManipulateResult::class, $manipulateResult);
        $this->assertInstanceOf(EndExecution::class, $endExecution);
    }
}
