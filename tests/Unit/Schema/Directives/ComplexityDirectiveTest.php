<?php declare(strict_types=1);

namespace Tests\Unit\Schema\Directives;

use GraphQL\Validator\Rules\QueryComplexity;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher as EventsDispatcher;
use Nuwave\Lighthouse\Events\BuildExtensionsResponse;
use Tests\TestCase;
use Tests\Utils\Queries\Foo;

final class ComplexityDirectiveTest extends TestCase
{
    public const CUSTOM_COMPLEXITY = 123;

    public function testDefaultComplexity(): void
    {
        $eventsDispatcher = $this->app->make(EventsDispatcher::class);

        /** @var array<int, BuildExtensionsResponse> $events */
        $events = [];
        $eventsDispatcher->listen(BuildExtensionsResponse::class, static function (BuildExtensionsResponse $event) use (&$events): void {
            $events[] = $event;
        });

        $max = 1;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            posts: [Post!]! @all
        }

        type Post {
            title: String
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, 2));

        $this->assertCount(1, $events);

        // TODO remove this check when updating the required version of webonyx/graphql-php
        if (method_exists(QueryComplexity::class, 'getQueryComplexity')) { // @phpstan-ignore function.alreadyNarrowedType (depends on the used library version)
            $event = $events[0];
            $this->assertSame(2, $event->queryComplexity);
        }
    }

    public function testKnowsPagination(): void
    {
        $max = 20;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            posts: [Post!]! @paginate
        }

        type Post {
            title: String
        }
        GRAPHQL;

        // 1 + (2 for data & title * 10 first items)
        $expectedCount = 21;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts(first: 10) {
                data {
                    title
                }
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, $expectedCount));
    }

    public function testCountsUnlimitedPaginationAsSingleItem(): void
    {
        $max = 1;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            posts: [Post!]! @paginate(allowUnlimited: true, defaultCount: 10)
        }

        type Post {
            title: String
        }
        GRAPHQL;

        // 1 + (2 for data & title * 1 item, because the number of items is unknown)
        $expectedCount = 3;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts(first: null) {
                data {
                    title
                }
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, $expectedCount));
    }

    public function testIgnoresFirstArgumentUnrelatedToPagination(): void
    {
        $max = 1;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            posts(first: String!): [Post!]! @all
        }

        type Post {
            title: String
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts(first: "named like the generated argument of @paginate, but should not increase complexity here") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, 2));
    }

    public function testCustomComplexityResolver(): void
    {
        $max = 1;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type Query {
            foo: ID @complexity(resolver: "{$this->qualifyTestResolver('complexity')}")
        }
GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, self::CUSTOM_COMPLEXITY));
    }

    public function testResolvesComplexityResolverThroughDefaultNamespace(): void
    {
        $max = 1;
        $this->setMaxQueryComplexity($max);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @complexity(resolver: "Foo@complexity")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertGraphQLErrorMessage(QueryComplexity::maxQueryComplexityErrorMessage($max, Foo::THE_ANSWER));
    }

    public static function complexity(): int
    {
        return self::CUSTOM_COMPLEXITY;
    }

    private function setMaxQueryComplexity(int $max): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.security.max_query_complexity', $max);
    }
}
