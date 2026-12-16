<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use Faker\Provider\Lorem;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\User;

final class BelongsToManyTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Role {
        id: ID!
        name: String
        users: [User!] @belongsToMany
        pivot: UserRolePivot
    }

    type User {
        id: ID!
        name: String
        roles: [Role!] @belongsToMany
    }

    type UserRolePivot {
        meta: String
    }

    type Mutation {
        createRole(input: CreateRoleInput! @spread): Role @create
        updateRole(input: UpdateRoleInput! @spread): Role @update
        upsertRole(input: UpsertRoleInput! @spread): Role @upsert
        createUser(input: CreateUserInput! @spread): User @create
        pivotsUpdateUser(input: UpsertUserInput! @spread): User @update
    }

    input CreateRoleInput {
        name: String
        users: CreateUserRelation
    }

    input CreateUserRelation {
        create: [CreateUserInput!]
        upsert: [UpsertUserInput!]
        connect: [ID!]
        sync: [ID!]
    }

    input CreateUserInput {
        name: String
    }

    input UpdateRoleInput {
        id: ID!
        name: String
        users: UpdateUserRelation
    }

    input UpdateUserRelation {
        create: [CreateUserInput!]
        update: [UpdateUserInput!]
        upsert: [UpsertUserInput!]
        delete: [ID!]
        connect: [ID!]
        sync: [ID!]
        syncWithoutDetaching: [ID!]
        disconnect: [ID!]
    }

    input UpdateUserInput {
        id: ID!
        name: String
    }

    input UpsertRoleInput {
        id: ID
        name: String
        users: UpsertUserRelation
    }

    input UpsertUserRelation {
        create: [CreateUserInput!]
        update: [UpdateUserInput!]
        upsert: [UpsertUserInput!]
        delete: [ID!]
        connect: [ID!]
        sync: [ID!]
        disconnect: [ID!]
    }

    input UpsertUserInput {
        id: ID
        name: String
        roles: UpdateRoleRelation
    }

    input UpdateRoleRelation {
        sync: [UpdateUserRolePivot!]
        syncWithoutDetaching: [UpdateUserRolePivot!]
        connect: [UpdateUserRolePivot!]
    }

    input UpdateUserRolePivot {
        id: ID! # role ID
        meta: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testSyncWithoutDetaching(): void
    {
        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createRole(input: {
                name: "foobar"
                users: {
                    create: [
                        {
                            name: "user2"
                        }
                    ]
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $role = Role::query()->sole();
        $user2 = User::query()->where('name', 'user2')->sole();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateRole(input: {
                id: {$role->id}
                users: {
                    syncWithoutDetaching: [{$user1->id}]
                }
            }) {
                id
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateRole' => [
                    'id' => (string) $role->id,
                    'users' => [
                        [
                            'id' => (string) $user2->id,
                        ],
                        [
                            'id' => (string) $user1->id,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithNewBelongsToMany(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createRole(input: {
                name: "foobar"
                users: {
                    create: [
                        {
                            name: "bar"
                        },
                        {
                            name: "foo"
                        }
                    ]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $role = Role::query()->sole();
        $bar = User::query()->where('name', 'bar')->sole();

        $response->assertJson([
            'data' => [
                'createRole' => [
                    'id' => (string) $role->id,
                    'name' => 'foobar',
                    'users' => [
                        [
                            'id' => (string) $bar->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertWithBelongsToManyOnNonExistentData(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertRole(input: {
                id: 1
                name: "is_user"
                users: {
                    upsert: [
                        {
                            id: 10
                            name: "user1"
                        },
                        {
                            id: 20
                            name: "user2"
                        }
                    ]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertRole' => [
                    'id' => '1',
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => '10',
                            'name' => 'user1',
                        ],
                        [
                            'id' => '20',
                            'name' => 'user2',
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
        $this->assertSame('is_user', $role->name);
    }

    public function testUpsertBelongsToManyWithoutId(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertRole(input: {
                name: "is_user"
                users: {
                    upsert: [
                        {
                            name: "user1"
                        },
                        {
                            name: "user2"
                        }
                    ]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $role = Role::query()->sole();
        $user1 = User::query()->where('name', 'user1')->sole();
        $user2 = User::query()->where('name', 'user2')->sole();

        $response->assertJson([
            'data' => [
                'upsertRole' => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => (string) $user1->id,
                            'name' => 'user1',
                        ],
                        [
                            'id' => (string) $user2->id,
                            'name' => 'user2',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertCount(2, $role->users()->get());
        $this->assertSame('is_user', $role->name);
    }

    public function testCreateAndConnectWithBelongsToMany(): void
    {
        $userOne = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userOne);
        $userOne->name = 'user_one';
        $userOne->save();

        $userTwo = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userTwo);
        $userTwo->name = 'user_two';
        $userTwo->save();

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createRole(input: {
                name: "foobar"
                users: {
                    connect: [{$userOne->id}, {$userTwo->id}]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $role = Role::query()->sole();

        $response->assertJson([
            'data' => [
                'createRole' => [
                    'id' => (string) $role->id,
                    'name' => 'foobar',
                    'users' => [
                        [
                            'id' => (string) $userOne->id,
                            'name' => 'user_one',
                        ],
                        [
                            'id' => (string) $userTwo->id,
                            'name' => 'user_two',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreationAndConnectWithBelongsToMany(): void
    {
        $userOne = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userOne);
        $userOne->name = 'user_one';
        $userOne->save();

        $userTwo = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $userTwo);
        $userTwo->name = 'user_two';
        $userTwo->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertRole(input: {
                id: 1
                name: "foobar"
                users: {
                    connect: [{$userOne->id}, {$userTwo->id}]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertRole' => [
                    'id' => '1',
                    'name' => 'foobar',
                    'users' => [
                        [
                            'id' => (string) $userOne->id,
                            'name' => 'user_one',
                        ],
                        [
                            'id' => (string) $userTwo->id,
                            'name' => 'user_two',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithBelongsToMany(): void
    {
        $role = factory(Role::class)->make();
        $this->assertInstanceOf(Role::class, $role);
        $role->name = 'is_admin';
        $role->save();

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateRole(input: {
                id: {$role->id}
                name: "is_user"
                users: {
                    create: [
                        {
                            name: "user1"
                        },
                        {
                            name: "user2"
                        }
                    ]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $user1 = User::query()->where('name', 'user1')->sole();
        $user2 = User::query()->where('name', 'user2')->sole();

        $response->assertJson([
            'data' => [
                'updateRole' => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => (string) $user1->id,
                            'name' => 'user1',
                        ],
                        [
                            'id' => (string) $user2->id,
                            'name' => 'user2',
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
        $this->assertSame('is_user', $role->name);
    }

    public function testAllowsNullOperations(): void
    {
        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateRole(input: {
                id: {$role->id}
                name: "is_user"
                users: {
                    create: null
                    update: null
                    upsert: null
                    delete: null
                    connect: null
                    sync: null
                    syncWithoutDetaching: null
                    disconnect: null
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateRole' => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [],
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreationWithBelongsToMany(): void
    {
        $role = factory(Role::class)->make();
        $this->assertInstanceOf(Role::class, $role);
        $role->name = 'is_admin';
        $role->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateRole(input: {
                id: {$role->id}
                name: "is_user"
                users: {
                    upsert: [
                        {
                            id: 1
                            name: "user1"
                        },
                        {
                            id: 2
                            name: "user2"
                        }
                    ]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateRole' => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => '1',
                            'name' => 'user1',
                        ],
                        [
                            'id' => '2',
                            'name' => 'user2',
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
        $this->assertSame('is_user', $role->name);
    }

    /** @return iterable<array{string}> */
    public static function existingModelMutations(): iterable
    {
        yield 'Update action' => ['update'];
        yield 'Upsert action' => ['upsert'];
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateWithBelongsToMany(string $action): void
    {
        $role = factory(Role::class)->make();
        $this->assertInstanceOf(Role::class, $role);
        $role->name = 'is_admin';
        $role->save();

        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);
        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);
        $role->users()->attach($user1);
        $role->users()->attach($user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                name: "is_user"
                users: {
                    {$action}: [{
                        id: {$user1->id}
                        name: "user1"
                    },
                    {
                        id: {$user2->id}
                        name: "user2"
                    }]
                }
            }) {
                id
                name
                users {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => (string) $user1->id,
                            'name' => 'user1',
                        ],
                        [
                            'id' => (string) $user2->id,
                            'name' => 'user2',
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
        $this->assertSame('is_user', $role->name);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDeleteWithBelongsToMany(string $action): void
    {
        $role = factory(Role::class)->make();
        $this->assertInstanceOf(Role::class, $role);
        $role->name = 'is_admin';
        $role->save();

        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);
        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);
        $role->users()->attach($user1);
        $role->users()->attach($user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                name: "is_user"
                users: {
                    delete: [{$user1->id}]
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'name' => 'is_user',
                    'users' => [
                        [
                            'id' => (string) $user2->id,
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(1, $role->users()->get());
        $this->assertSame('is_user', $role->name);

        $this->assertNull(User::find($user1->id));
        $this->assertNotNull(User::find($user2->id));
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testConnectWithBelongsToMany(string $action): void
    {
        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);

        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $role->users()
            ->attach($user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                users: {
                    connect: [{$user1->id}]
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'users' => [
                        [
                            'id' => (string) $user2->id,
                        ],
                        [
                            'id' => (string) $user1->id,
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testSyncWithBelongsToMany(string $action): void
    {
        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);

        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);
        $role->users()
            ->attach($user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                users: {
                    sync: [{$user1->id}, {$user2->id}]
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'users' => [
                        [
                            'id' => (string) $user2->id,
                        ],
                        [
                            'id' => (string) $user1->id,
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(2, $role->users()->get());
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDisconnectWithBelongsToMany(string $action): void
    {
        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);
        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);
        $role->users()->attach($user1);
        $role->users()->attach($user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                users: {
                    disconnect: [{$user1->id}]
                }
            }) {
                id
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'users' => [
                        [
                            'id' => (string) $user2->id,
                        ],
                    ],
                ],
            ],
        ]);

        $role = Role::query()->firstOrFail();
        $this->assertCount(1, $role->users()->get());

        $this->assertNotNull(User::find($user1->id));
        $this->assertNotNull(User::find($user2->id));
    }

    public function testSyncExistingUsersDuringCreateToABelongsToManyRelation(): void
    {
        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);
        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createRole(input: {
                name: "foobar"
                users: {
                    sync: [{$user1->id}, {$user2->id}]
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL);

        $role = Role::query()->sole();

        $response->assertJson([
            'data' => [
                'createRole' => [
                    'id' => (string) $role->id,
                    'name' => 'foobar',
                    'users' => [
                        [
                            'id' => (string) $user1->id,
                        ],
                        [
                            'id' => (string) $user2->id,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testSyncExistingUsersDuringCreateUsingUpsertToABelongsToManyRelation(): void
    {
        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);
        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertRole(input: {
                id: 1
                name: "foobar"
                users: {
                    sync: [{$user1->id}, {$user2->id}]
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertRole' => [
                    'id' => '1',
                    'name' => 'foobar',
                    'users' => [
                        [
                            'id' => (string) $user1->id,
                        ],
                        [
                            'id' => (string) $user2->id,
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDisconnectAllRelatedModelsOnEmptySync(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $role = factory(Role::class)->make();
        $this->assertInstanceOf(Role::class, $role);
        $user->roles()->save($role);

        $this->assertCount(1, $role->users);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Role(input: {
                id: {$role->id}
                users: {
                    sync: []
                }
            }) {
                id
                name
                users {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Role" => [
                    'id' => (string) $role->id,
                    'users' => [],
                ],
            ],
        ]);

        $role->refresh();

        $this->assertCount(0, $role->users);
    }

    public function testConnectUserWithRoleAndPivotMetaByUsingSync(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $role1 = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role1);

        $role2 = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role2);
        $user->roles()->attach($role2);

        $meta = Lorem::sentence();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation (\$meta: String) {
            pivotsUpdateUser(input: {
                id: {$user->id},
                roles: {
                    sync: [
                        {
                            id: {$role1->id},
                            meta: \$meta
                        },
                        {
                            id: {$role2->id}
                        }
                    ]
                },
            }) {
                roles {
                    id
                    pivot {
                        meta
                    }
                }
            }
        }
        GRAPHQL, [
            'meta' => $meta,
        ])->assertJson([
            'data' => [
                'pivotsUpdateUser' => [
                    'roles' => [
                        [
                            'id' => $role2->id,
                            'pivot' => [
                                'meta' => null,
                            ],
                        ],
                        [
                            'id' => $role1->id,
                            'pivot' => [
                                'meta' => $meta,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testConnectUserWithRoleAndPivotMetaByUsingSyncWithoutDetach(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $role1 = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role1);
        $role2 = factory(Role::class)->create();
        $user->roles()->attach($role2);

        $meta = Lorem::sentence();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation (\$meta: String) {
            pivotsUpdateUser(input: {
                id: {$user->id},
                roles: {
                    syncWithoutDetaching: [
                        {
                            id: {$role1->id},
                            meta: \$meta
                        }
                    ]
                },
            }) {
                roles {
                    pivot {
                        meta
                    }
                }
            }
        }
        GRAPHQL, [
            'meta' => $meta,
        ])->assertJson([
            'data' => [
                'pivotsUpdateUser' => [
                    'roles' => [
                        [
                            'pivot' => [
                                'meta' => null,
                            ],
                        ],
                        [
                            'pivot' => [
                                'meta' => $meta,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testConnectUserWithRoleAndPivotMetaByUsingConnect(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);
        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $meta = Lorem::sentence();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation (\$meta: String) {
            pivotsUpdateUser(input: {
                id: {$user->id},
                roles: {
                    connect: [
                        {
                            id: {$role->id},
                            meta: \$meta
                        }
                    ]
                },
            }) {
                roles {
                    pivot {
                        meta
                    }
                }
            }
        }
        GRAPHQL, [
            'meta' => $meta,
        ])->assertJson([
            'data' => [
                'pivotsUpdateUser' => [
                    'roles' => [
                        [
                            'pivot' => [
                                'meta' => $meta,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
