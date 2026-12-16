<?php declare(strict_types=1);

namespace Tests\Integration\WhereConditions;

use Nuwave\Lighthouse\WhereConditions\WhereConditionsServiceProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Company;
use Tests\Utils\Models\Location;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\User;

final class WhereDoesntHaveConditionsDirectiveTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type User {
        id: ID!
    }

    type Post {
        id: ID!
    }

    type Location {
        id: ID!
    }

    type Query {
        posts(
            doesntHaveUserCompany: _ @whereDoesntHaveConditions(relation: "user.company")
        ): [Post!]! @all

        users(
            doesntHaveCompany: _ @whereDoesntHaveConditions(relation: "company")
            doesntHaveRoles: _ @whereDoesntHaveConditions(relation: "roles")
        ): [User!]! @all

        withoutRelation(
            doesntHaveCompany: _ @whereDoesntHaveConditions
        ): [User!]! @all

        locations(
            doesntHaveChildren: _ @whereDoesntHaveConditions(columns: ["id"])
        ): [Location!]! @all
    }
    GRAPHQL;

    protected function getPackageProviders($app): array
    {
        return array_merge(
            parent::getPackageProviders($app),
            [WhereConditionsServiceProvider::class],
        );
    }

    public function testAbsenceWithEmptyCondition(): void
    {
        $userWithoutCompany = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userWithoutCompany);
        $userWithoutCompany->company()->dissociate();
        $userWithoutCompany->save();

        factory(User::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(
                doesntHaveCompany: {}
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $userWithoutCompany->id,
                    ],
                ],
            ],
        ]);
    }

    public function testIgnoreNullCondition(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(
                doesntHaveCompany: null
            ) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWithoutRelationName(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $otherUser = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $otherUser);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($companyID: Mixed!) {
            withoutRelation(
                doesntHaveCompany: {
                    column: "id"
                    value: $companyID
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'companyID' => $user->company_id,
        ])->assertExactJson([
            'data' => [
                'withoutRelation' => [
                    [
                        'id' => (string) $otherUser->id,
                    ],
                ],
            ],
        ]);
    }

    public function testOperatorOr(): void
    {
        $users = factory(User::class, 4)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($firstCompanyID: Mixed!, $thirdCompanyID: Mixed!) {
            users(
                doesntHaveCompany: {
                    OR: [
                        {
                            column: "id"
                            value: $firstCompanyID
                        }
                        {
                            column: "id"
                            value: $thirdCompanyID
                        }
                    ]
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'firstCompanyID' => $users[0]->company_id,
            'thirdCompanyID' => $users[2]->company_id,
        ])->assertSimilarJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $users[1]->id,
                    ],
                    [
                        'id' => (string) $users[3]->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWhereDoesntHaveBelongsToMany(): void
    {
        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $otherRole = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $otherRole);

        $userWithRole = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithRole);
        $userWithRole->roles()->attach($role);

        $userWithOtherRole = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithOtherRole);
        $userWithOtherRole->roles()->attach($otherRole);

        $userWithBothRoles = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithBothRoles);
        $userWithBothRoles->roles()->attach([$role->id, $otherRole->id]);

        $userWithoutRoles = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithoutRoles);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($roleID: Mixed!) {
            users(
                doesntHaveRoles: {
                    column: "id"
                    value: $roleID
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'roleID' => $role->id,
        ])->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'id' => (string) $userWithOtherRole->id,
                    ],
                    [
                        'id' => (string) $userWithoutRoles->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWhereDoesntHaveNestedRelationWithDotNotation(): void
    {
        $company = factory(Company::class)->create();
        $this->assertInstanceOf(Company::class, $company);

        $userOfCompany = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userOfCompany);
        $userOfCompany->company()->associate($company);
        $userOfCompany->save();

        $postOfUserOfCompany = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $postOfUserOfCompany);
        $postOfUserOfCompany->user()->associate($userOfCompany);
        $postOfUserOfCompany->save();

        $postOfUserOfOtherCompany = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $postOfUserOfOtherCompany);

        $userWithoutCompany = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userWithoutCompany);
        $userWithoutCompany->company()->dissociate();
        $userWithoutCompany->save();

        $postOfUserWithoutCompany = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $postOfUserWithoutCompany);
        $postOfUserWithoutCompany->user()->associate($userWithoutCompany);
        $postOfUserWithoutCompany->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($companyID: Mixed!) {
            posts(
                doesntHaveUserCompany: {
                    column: "id"
                    value: $companyID
                }
            ) {
                id
            }
        }
        GRAPHQL, [
            'companyID' => $company->id,
        ])->assertExactJson([
            'data' => [
                'posts' => [
                    [
                        'id' => (string) $postOfUserOfOtherCompany->id,
                    ],
                    [
                        'id' => (string) $postOfUserWithoutCompany->id,
                    ],
                ],
            ],
        ]);
    }

    public function testWhereDoesntHaveHasManySameTableRelationship(): void
    {
        $parent = factory(Location::class)->create();
        $this->assertInstanceOf(Location::class, $parent);

        $child = factory(Location::class)->make();
        $this->assertInstanceOf(Location::class, $child);
        $child->parent()->associate($parent);
        $child->save();

        $otherParent = factory(Location::class)->create();
        $this->assertInstanceOf(Location::class, $otherParent);

        $otherChild = factory(Location::class)->make();
        $this->assertInstanceOf(Location::class, $otherChild);
        $otherChild->parent()->associate($otherParent);
        $otherChild->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        query ($doesntHaveChildren: QueryLocationsDoesntHaveChildrenWhereDoesntHaveConditions) {
            locations(doesntHaveChildren: $doesntHaveChildren) {
                id
            }
        }
        GRAPHQL, [
            'doesntHaveChildren' => [
                'column' => 'ID',
                'value' => $child->id,
            ],
        ])->assertExactJson([
            'data' => [
                'locations' => [
                    [
                        'id' => (string) $child->id,
                    ],
                    [
                        'id' => (string) $otherParent->id,
                    ],
                    [
                        'id' => (string) $otherChild->id,
                    ],
                ],
            ],
        ]);
    }
}
