<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Values;

use Tests\TestCase;

final class FieldValueTest extends TestCase
{
    public function testFieldsWithSamePathFromInlineFragmentsOnUnionUseTheirOwnArguments(): void
    {
        $this->mockResolver([
            ['__typename' => 'Tag'],
            ['__typename' => 'Storyline'],
            ['__typename' => 'Tag'],
            ['__typename' => 'Storyline'],
        ], 'items');
        $this->mockResolver(static fn (mixed $root, array $args): int => $args['first'], 'articles');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            items: [Item!]! @mock(key: "items")
        }

        union Item = Tag | Storyline

        type Tag {
            articles(first: Int!): Int! @mock(key: "articles")
        }

        type Storyline {
            articles(first: Int!): Int! @mock(key: "articles")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            items {
                ... on Tag {
                    articles(first: 1)
                }
                ... on Storyline {
                    articles(first: 5)
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'items' => [
                    ['articles' => 1],
                    ['articles' => 5],
                    ['articles' => 1],
                    ['articles' => 5],
                ],
            ],
        ]);
    }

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
}
