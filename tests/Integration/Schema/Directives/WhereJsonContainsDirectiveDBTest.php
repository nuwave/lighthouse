<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Tests\DBTestCase;
use Tests\Utils\Models\User;

final class WhereJsonContainsDirectiveDBTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Query {
        users(language: String! @whereJsonContains(key: "preferences->languages")): [User!]! @all
    }

    type User {
        id: ID!
    }
    GRAPHQL;

    public function testApplyWhereJsonContainsFilter(): void
    {
        $userWithEnglish = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userWithEnglish);
        $userWithEnglish->preferences = ['languages' => ['en']];
        $userWithEnglish->save();

        $userWithFrench = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userWithFrench);
        $userWithFrench->preferences = ['languages' => ['fr']];
        $userWithFrench->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(language: "en") {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $userWithEnglish->id,
                    ],
                ],
            ],
        ]);
    }
}
