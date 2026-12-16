<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Values;

use GraphQL\Language\Parser;
use GraphQL\Type\Definition\ResolveInfo;
use Nuwave\Lighthouse\Exceptions\AuthenticationException;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSet;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSetFactory;
use Nuwave\Lighthouse\GraphQL;
use Nuwave\Lighthouse\Support\Contracts\CreatesContext;
use Tests\TestCase;

final class FieldValueTest extends TestCase
{
    public function testFieldsWithSamePathAndParentTypeFromDifferentFieldNodesUseTheirOwnArguments(): void
    {
        $this->mockResolver([
            ['__typename' => 'Tag'],
            ['__typename' => 'Storyline'],
        ], 'items');
        $this->mockResolver([], 'latest');
        $this->mockResolver(static fn (mixed $root, array $args): int => $args['first'], 'comments');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            items: [Item!]! @mock(key: "items")
        }

        union Item = Tag | Storyline

        type Tag {
            latest: Article! @mock(key: "latest")
        }

        type Storyline {
            latest: Article! @mock(key: "latest")
        }

        type Article {
            comments(first: Int!): Int! @mock(key: "comments")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            items {
                ... on Tag {
                    latest {
                        comments(first: 1)
                    }
                }
                ... on Storyline {
                    latest {
                        comments(first: 5)
                    }
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'items' => [
                    ['latest' => ['comments' => 1]],
                    ['latest' => ['comments' => 5]],
                ],
            ],
        ]);
    }

    public function testTransformsArgumentsOnceForAllItemsOfAList(): void
    {
        $this->mockResolver([[], [], []], 'articles');
        $this->mockResolver(static fn (mixed $root, array $args): int => $args['first'], 'comments');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            articles: [Article!]! @mock(key: "articles")
        }

        type Article {
            comments(first: Int!): Int! @mock(key: "comments")
        }
        GRAPHQL;

        $argumentSetFactory = $this->app->make(ArgumentSetFactory::class);
        $argumentSetFactorySpy = $this->createMock(ArgumentSetFactory::class);
        $argumentSetFactorySpy
            ->expects($this->exactly(2))
            ->method('fromResolveInfo')
            ->willReturnCallback(static fn (array $args, ResolveInfo $resolveInfo): ArgumentSet => $argumentSetFactory->fromResolveInfo($args, $resolveInfo));
        $this->app->instance(ArgumentSetFactory::class, $argumentSetFactorySpy);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            articles {
                comments(first: 1)
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'articles' => [
                    ['comments' => 1],
                    ['comments' => 1],
                    ['comments' => 1],
                ],
            ],
        ]);
    }

    public function testFieldNodeOnInterfaceUsesTheArgumentsOfEachParentType(): void
    {
        $this->mockResolver([
            ['__typename' => 'Tag'],
            ['__typename' => 'Storyline'],
        ], 'items');
        $this->mockResolver(static fn (mixed $root, array $args): array => array_keys($args), 'argumentNames');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            items: [Named!]! @mock(key: "items")
        }

        interface Named {
            argumentNames(value: String!): [String!]!
        }

        type Tag implements Named {
            argumentNames(value: String! @rename(attribute: "renamed")): [String!]! @mock(key: "argumentNames")
        }

        type Storyline implements Named {
            argumentNames(value: String!): [String!]! @mock(key: "argumentNames")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            items {
                argumentNames(value: "foo")
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'items' => [
                    ['argumentNames' => ['renamed']],
                    ['argumentNames' => ['value']],
                ],
            ],
        ]);
    }

    public function testTransformsArgumentsAgainWhenTheSameDocumentIsExecutedAgain(): void
    {
        $this->mockResolver(static fn (mixed $root, array $args): int => $args['first'], 'comments');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            comments(first: Int!): Int! @mock(key: "comments")
        }
        GRAPHQL;

        $graphQL = $this->app->make(GraphQL::class);
        $context = $this->app->make(CreatesContext::class)->generate(null);
        $query = Parser::parse(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($first: Int!) {
            comments(first: $first)
        }
        GRAPHQL);

        $this->assertSame(
            ['data' => ['comments' => 1]],
            $graphQL->executeParsedQuery($query, $context, ['first' => 1]),
        );
        $this->assertSame(
            ['data' => ['comments' => 5]],
            $graphQL->executeParsedQuery($query, $context, ['first' => 5]),
        );
    }

    public function testTransformsArgsBeforeCustomFieldMiddleware(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo(id: ID! @trim): Foo @customFieldMiddleware
        }

        type Foo {
            id: String!
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo(id: "   foo   ") {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => [
                    'id' => 'foo',
                ],
            ],
        ]);
    }

    public function testFieldMiddlewareResolveInDefinitionOrder(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User!
                @guard
                @can(ability: "adminOnly")
                @mock
        }

        type User {
            name: String
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage(AuthenticationException::MESSAGE);
    }
}
