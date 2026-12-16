<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\CustomPrimaryKey;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class HasManyTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID!
        name: String!
    }

    type User {
        id: ID!
        name: String
        tasks: [Task!]! @hasMany
    }

    type Mutation {
        createUser(input: CreateUserInput! @spread): User @create
        updateUser(input: UpdateUserInput! @spread): User @update
        upsertUser(input: UpsertUserInput! @spread): User @upsert
    }

    input CreateUserInput {
        name: String
        tasks: CreateTaskRelation
    }

    input CreateTaskRelation {
        create: [CreateTaskInput!]
        upsert: [UpsertTaskInput!]
        connect: [ID!]
    }

    input CreateTaskInput {
        name: String
    }

    input UpdateUserInput {
        id: ID!
        name: String
        tasks: UpdateTaskRelation
    }

    input UpdateTaskRelation {
        create: [CreateTaskInput!]
        update: [UpdateTaskInput!]
        upsert: [UpsertTaskInput!]
        delete: [ID!]
        connect: [ID!]
        disconnect: [ID!]
    }

    input UpdateTaskInput {
        id: ID!
        name: String
    }

    input UpsertUserInput {
        id: ID
        name: String
        tasks: UpsertTaskRelation
    }

    input UpsertTaskRelation {
        create: [CreateTaskInput!]
        update: [UpdateTaskInput!]
        upsert: [UpsertTaskInput!]
        delete: [ID!]
        connect: [ID!]
        disconnect: [ID!]
    }

    input UpsertTaskInput {
        id: ID
        name: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testCreateWithNewHasMany(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createUser(input: {
                name: "foo"
                tasks: {
                    create: [
                        {
                            name: "bar"
                        }
                    ]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $user = User::query()->sole();
        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'createUser' => [
                    'id' => (string) $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithConnectHasMany(): void
    {
        $task1 = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task1);

        $task2 = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task2);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            mutation ($input: CreateUserInput!) {
                createUser(input: $input) {
                    name
                    tasks {
                        id
                        name
                    }
                }
            }
        GRAPHQL,
            [
                'input' => [
                    'name' => 'foo',
                    'tasks' => [
                        'connect' => [
                            $task1->id,
                            $task2->id,
                        ],
                    ],
                ],
            ],
        )->assertSimilarJson([
            'data' => [
                'createUser' => [
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task1->id,
                            'name' => $task1->name,
                        ],
                        [
                            'id' => (string) $task2->id,
                            'name' => $task2->name,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateUser(input: {
                id: {$user->id}
                name: "foo"
                tasks: {
                    create: null
                    update: null
                    upsert: null
                    delete: null
                }
            }) {
                name
                tasks {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateUser' => [
                    'name' => 'foo',
                    'tasks' => [],
                ],
            ],
        ]);
    }

    public function testUpsertWithNewHasMany(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createUser(input: {
                name: "foo"
                tasks: {
                    upsert: [{
                        id: 1
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $user = User::query()->sole();

        $response->assertJson([
            'data' => [
                'createUser' => [
                    'id' => (string) $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => '1',
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertHasManyWithoutId(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertUser(input: {
                name: "foo"
                tasks: {
                    upsert: [{
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $user = User::query()->sole();
        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertUser' => [
                    'id' => (string) $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateUsingUpsertWithNewHasMany(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertUser(input: {
                id: 1
                name: "foo"
                tasks: {
                    upsert: [{
                        id: 1
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertUser' => [
                    'id' => '1',
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => '1',
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @return iterable<array{string}> */
    public static function existingModelMutations(): iterable
    {
        yield 'Update action' => ['update'];
        yield 'Upsert action' => ['upsert'];
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testCreateHasMany(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}User(input: {
                id: {$user->id}
                name: "foo"
                tasks: {
                    create: [{
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                "{$action}User" => [
                    'id' => (string) $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateHasMany(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $user->tasks()->save($task);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}User(input: {
                id: {$user->id}
                name: "foo"
                tasks: {
                    update: [{
                        id: {$task->id}
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}User" => [
                    'id' => "{$user->id}",
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpsertHasMany(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $user->tasks()->save($task);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}User(input: {
                id: {$user->id}
                name: "foo"
                tasks: {
                    upsert: [{
                        id: {$task->id}
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}User" => [
                    'id' => "{$user->id}",
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => (string) $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDeleteHasMany(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $user->tasks()->save($task);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}User(input: {
                id: {$user->id}
                name: "foo"
                tasks: {
                    delete: [{$task->id}]
                }
            }) {
                id
                name
                tasks {
                    id
                    name
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}User" => [
                    'id' => "{$user->id}",
                    'name' => 'foo',
                    'tasks' => [],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testConnectHasMany(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task1 = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task1);

        $task2 = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task2);

        $actionInputName = ucfirst($action);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation (\$input: {$actionInputName}UserInput!) {
                {$action}User(input: \$input) {
                    id
                    name
                    tasks {
                        id
                        name
                    }
                }
            }
        GRAPHQL,
            [
                'input' => [
                    'id' => $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        'connect' => [
                            $task1->id,
                            $task2->id,
                        ],
                    ],
                ],
            ],
        )->assertSimilarJson([
            'data' => [
                "{$action}User" => [
                    'id' => "{$user->id}",
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => "{$task1->id}",
                            'name' => $task1->name,
                        ],
                        [
                            'id' => "{$task2->id}",
                            'name' => $task2->name,
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDisconnectHasMany(string $action): void
    {
        $user = factory(User::class)->create();

        $taskDisconnect = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $taskDisconnect);
        $taskDisconnect->user()->associate($user);
        $taskDisconnect->save();

        $taskKeep = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $taskKeep);
        $taskKeep->user()->associate($user);
        $taskKeep->save();

        $actionInputName = ucfirst($action);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation (\$input: {$actionInputName}UserInput!) {
                {$action}User(input: \$input) {
                    id
                    name
                    tasks {
                        id
                        name
                    }
                }
            }
        GRAPHQL, [
            'input' => [
                'id' => $user->id,
                'name' => 'foo',
                'tasks' => [
                    'disconnect' => [
                        $taskDisconnect->id,
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                "{$action}User" => [
                    'id' => "{$user->id}",
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => "{$taskKeep->id}",
                            'name' => $taskKeep->name,
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertNull($taskDisconnect->refresh()->user);
    }

    public function testUpsertAcrossPivotTableOverrideExistingModel(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String!
            roles: [Role!] @belongsToMany
        }

        type Role {
            id: ID!
            name: String!
        }

        type Mutation {
            upsertUser(input: UpsertUserInput! @spread): User @upsert
        }

        input UpsertUserInput {
            id: ID
            name: String!
            roles: UpsertRolesHasMany
        }

        input UpsertRolesHasMany {
            upsert: [UpsertRoleInput!]
        }

        input UpsertRoleInput {
            id: ID
            name: String!
            users: UpsertRoleUsersRelation
        }

        input UpsertRoleUsersRelation {
            sync: [ID!]
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        // Create the first User with a Role.
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertUser(input: {
                name: "foo"
                roles: {
                    upsert: [{
                        name: "bar"
                    }]
                }
            }) {
                id
                name
                roles {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $firstUser = User::query()->sole();
        $role = Role::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertUser' => [
                    'id' => (string) $firstUser->id,
                    'name' => 'foo',
                    'roles' => [
                        [
                            'id' => (string) $role->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        // The first User has the first Role.
        $this->assertSame([$firstUser->id], $role->users()->pluck('users.id')->toArray());

        // Create another User.
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertUser(input: {
                id: "{$firstUser->id}"
                name: "fooz"
                roles: {
                    upsert: [{
                        id: "{$role->id}"
                        name: "baz"
                        users: {
                            sync: ["{$user->id}"] # Here the first User is switching the relationship of the first Role to another User.
                        }
                    }]
                }
            }) {
                id
                name
                roles {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertUser' => [
                    'id' => (string) $firstUser->id,
                    'name' => 'fooz',
                    'roles' => [],
                ],
            ],
        ]);

        $this->assertSame([$user->id], $role->users()->pluck('users.id')->toArray());
    }

    public function testConnectModelWithCustomKey(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User @first
        }

        type CustomPrimaryKey {
            custom_primary_key_id: ID!
            users: [User!] @belongsTo
        }

        type User {
            id: ID!
            name: String
            customPrimaryKeys: [CustomPrimaryKey!] @hasMany
        }

        type Mutation {
            createUser(input: CreateUserInput! @spread): User @create
            updateUser(input: UpdateUserInput! @spread): User @update
        }

        input CreateUserInput {
            name: String
            customPrimaryKeys: UpdateCustomPrimaryKeyHasMany
        }

        input UpdateUserInput {
            id: ID!
            name: String
            customPrimaryKeys: UpdateCustomPrimaryKeyHasMany
        }

        input UpdateCustomPrimaryKeyHasMany {
            connect: [ID!]
            disconnect: [ID!]
        }
        GRAPHQL;

        $first = factory(CustomPrimaryKey::class)->create();
        $this->assertInstanceOf(CustomPrimaryKey::class, $first);
        $second = factory(CustomPrimaryKey::class)->create();
        $this->assertInstanceOf(CustomPrimaryKey::class, $second);
        $third = factory(CustomPrimaryKey::class)->create();
        $this->assertInstanceOf(CustomPrimaryKey::class, $third);

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation {
                createUser(input: {
                    name: "foo"
                    customPrimaryKeys: {
                        connect: [{$first->custom_primary_key_id}, {$second->custom_primary_key_id}, {$third->custom_primary_key_id}]
                    }
                }) {
                    id
                    name
                    customPrimaryKeys {
                        custom_primary_key_id
                    }
                }
            }
        GRAPHQL);

        $user = User::query()->sole();
        $response->assertJson([
            'data' => [
                'createUser' => [
                    'id' => (string) $user->id,
                    'name' => 'foo',
                    'customPrimaryKeys' => [
                        [
                            'custom_primary_key_id' => (string) $first->custom_primary_key_id,
                        ],
                        [
                            'custom_primary_key_id' => (string) $second->custom_primary_key_id,
                        ],
                        [
                            'custom_primary_key_id' => (string) $third->custom_primary_key_id,
                        ],
                    ],
                ],
            ],
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation {
                updateUser(input: {
                    id: "{$user->id}"
                    name: "bar"
                    customPrimaryKeys: {
                        disconnect: [{$first->custom_primary_key_id}, {$second->custom_primary_key_id}]
                    }
                }) {
                    id
                    name
                    customPrimaryKeys {
                        custom_primary_key_id
                    }
                }
            }
        GRAPHQL)->assertJson([
            'data' => [
                'updateUser' => [
                    'id' => (string) $user->id,
                    'name' => 'bar',
                    'customPrimaryKeys' => [
                        [
                            'custom_primary_key_id' => (string) $third->custom_primary_key_id,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpdateNestedHasMany(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            mutation ($input: UpdateUserInput!) {
                updateUser(input: $input) {
                    id
                    name
                    tasks {
                        id
                        name
                    }
                }
            }
        GRAPHQL, [
            'input' => [
                'id' => $user->id,
                'name' => 'foo',
                'tasks' => [
                    'update' => [
                        [
                            'id' => $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                'updateUser' => [
                    'id' => $user->id,
                    'name' => 'foo',
                    'tasks' => [
                        [
                            'id' => $task->id,
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }
}
