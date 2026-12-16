<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\RoleUserPivot;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class BelongsToTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID!
        name: String!
        user: User @belongsTo
    }

    type User {
        id: ID!
        name: String!
    }

    type Mutation {
        createTask(input: CreateTaskInput! @spread): Task @create
        updateTask(input: UpdateTaskInput! @spread): Task @update
        upsertTask(input: UpsertTaskInput! @spread): Task @upsert
    }

    input CreateTaskInput {
        name: String
        user: CreateUserRelation
    }

    input CreateUserRelation {
        connect: ID
        create: CreateUserInput
        update: UpdateUserInput
        upsert: UpsertUserInput
    }

    input CreateUserInput {
        name: String!
    }

    input UpdateUserInput {
        id: ID!
        name: String
    }

    input UpdateTaskInput {
        id: ID!
        name: String
        user: UpdateUserRelation
    }

    input UpdateUserRelation {
        disconnect: Boolean
        delete: Boolean
    }

    input UpsertUserInput {
        id: ID
        name: String
    }

    input UpsertTaskInput {
        id: ID
        name: String
        user: UpsertUserRelation
    }

    input UpsertUserRelation {
        connect: ID
        create: CreateUserInput
        update: UpdateUserInput
        upsert: UpsertUserInput
        disconnect: Boolean
        delete: Boolean
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testCreateAndConnectWithBelongsTo(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    connect: {$user->id}
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testConnectNonExisting(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    connect: 1
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot connect non-existing User 1.');

        $this->assertSame(0, Task::count());
    }

    public function testConnectSoftDeleted(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createPost(input: CreatePostInput! @spread): Post! @create
        }

        type Post {
            id: ID!
        }

        input CreatePostInput {
            title: String!
            task: CreateTaskRelation
        }

        input CreateTaskRelation {
            connect: ID
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $task->delete();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($taskID: ID!) {
            createPost(input: {
                title: "foo"
                task: {
                    connect: $taskID
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'taskID' => $task->id,
        ])->assertGraphQLErrorMessage("Cannot connect non-existing Task {$task->id}.");

        $this->assertSame(0, Post::count());
    }

    public function testBelongsToExplicitNullHasNoEffect(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: null
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreateAndConnectWithBelongsTo(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    connect: {$user->id}
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    connect: null
                    create: null
                    update: null
                    upsert: null
                    disconnect: null
                    delete: null
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);
    }

    public function testCreateWithNewBelongsTo(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    create: {
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $user = User::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertWithNewBelongsTo(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    upsert: {
                        id: 1
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertBelongsToWithoutID(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                user: {
                    upsert: {
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $user = User::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertBelongsToWithIDNull(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                user: {
                    upsert: {
                        id: null
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $user = User::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreateWithNewBelongsTo(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    create: {
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL);

        $user = User::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreateWithNewUpsertBelongsTo(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    upsert: {
                        id: 1
                        name: "New User"
                    }
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
                    ],
                ],
            ],
        ]);
    }

    public function testCreateAndUpdateBelongsTo(): void
    {
        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = 'foo';
        $user->save();

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    update: {
                        id: {$user->id}
                        name: "bar"
                    }
                }
            }) {
                id
                name
                user {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                        'name' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertUsingCreateAndUpdateBelongsTo(): void
    {
        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = 'foo';
        $user->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    update: {
                        id: {$user->id}
                        name: "bar"
                    }
                }
            }) {
                id
                name
                user {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                        'name' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    /** @see https://github.com/nuwave/lighthouse/pull/2570 */
    public function testSavesOnlyOnceWithMultipleBelongsTo(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updateUser(input: UpdateUserInput! @spread): User! @update
        }

        type User {
            id: ID!
            name: String!
            company: Company
            team: Team
        }

        type Company {
            id: ID!
            name: String!
        }

        type Team {
            id: ID!
            name: String!
        }

        input UpdateUserInput {
            id: ID!
            name: String!
            company: UpdateCompanyBelongsTo
            team: UpdateTeamBelongsTo
        }

        input UpdateCompanyBelongsTo {
            update: UpdateCompanyInput
        }

        input UpdateCompanyInput {
            id: ID!
            name: String!
        }

        input UpdateTeamBelongsTo {
            update: UpdateTeamInput
        }

        input UpdateTeamInput {
            id: ID!
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = 'foo';
        $companyID = $user->company_id;
        $teamID = $user->team_id;
        $user->company()->dissociate();
        $user->team()->dissociate();
        $user->save();

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = self::withoutIdentifierQuotes($query->sql);
        });

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateUser(input: {
                id: {$user->id}
                name: "user"
                company: {
                    update: {
                        id: {$companyID}
                        name: "company"
                    }
                }
                team: {
                    update: {
                        id: {$teamID}
                        name: "team"
                    }
                }
            }) {
                id
                name
                company {
                    id
                    name
                }
                team {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateUser' => [
                    'id' => (string) $user->id,
                    'name' => 'user',
                    'company' => [
                        'id' => (string) $companyID,
                        'name' => 'company',
                    ],
                    'team' => [
                        'id' => (string) $teamID,
                        'name' => 'team',
                    ],
                ],
            ],
        ]);

        $updateUsersQueries = array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'update users'));
        $this->assertCount(1, $updateUsersQueries);
    }

    public function testUpsertUsingCreateAndUpdateUsingUpsertBelongsTo(): void
    {
        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = 'foo';
        $user->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    upsert: {
                        id: 1
                        name: "bar"
                    }
                }
            }) {
                id
                name
                user {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
                        'name' => 'bar',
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
    public function testUpdateAndDisconnectBelongsTo(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $user = $task->user()->create();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                user: {
                    disconnect: true
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);

        $this->assertNotNull(
            User::find($user->id),
            'Must not delete the second model.',
        );

        $task = Task::query()->findOrFail($task->id);
        $this->assertNull($task->user, 'Must disconnect the parent relationship.');
    }

    public function testCreateUsingUpsertAndDisconnectBelongsTo(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->user()->associate($user);
        $task->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertTask(input: {
                id: {$task->id}
                name: "foo"
                user: {
                    disconnect: true
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);

        $this->assertTrue(
            User::findOrFail($user->id)->exists,
            'Must not delete the second model.',
        );

        $task->refresh();
        $this->assertNull(
            $task->user_id,
            'Must disconnect the parent relationship.',
        );
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndDeleteBelongsTo(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->user()->associate($user);
        $task->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                user: {
                    delete: true
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);

        $this->assertNull(
            User::find($user->id),
            'This model should be deleted.',
        );

        $task->refresh();
        $this->assertNull(
            $task->user_id,
            'Must disconnect the parent relationship.',
        );
    }

    public function testCreateUsingUpsertAndDeleteBelongsTo(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    delete: true
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);

        $this->assertNotNull(
            User::find($user->id),
            'This model should NOT be deleted.',
        );

        $this->assertNull(
            Task::findOrFail(1)->user,
            'Must disconnect the parent relationship.',
        );
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDoesNotDeleteOrDisconnectOnFalsyValues(string $action): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->user()->associate($user);
        $task->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                user: {
                    delete: null
                    disconnect: false
                }
            }) {
                id
                name
                user {
                    id
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'user' => [
                        'id' => (string) $user->id,
                    ],
                ],
            ],
        ]);

        $task->refresh();

        $taskUser = $task->user;
        $this->assertNotNull($taskUser);

        $this->assertSame(
            $user->id,
            $taskUser->id,
            'The parent relationship remains untouched.',
        );
    }

    public function testUpsertAcrossTwoNestedBelongsToRelations(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            name: String!
            roles: [Role!] @belongsToMany
        }

        type Role {
            name: String!
        }

        type Mutation {
            upsertUser(input: UpsertUserInput! @spread): User @upsert
        }

        input UpsertUserInput {
            name: String!
            rolesPivot: UpsertRoleUserPivotBelongsTo
        }

        input UpsertRoleUserPivotBelongsTo {
            upsert: [UpsertRoleUserPivotInput!]
        }

        input UpsertRoleUserPivotInput {
            role: UpsertRoleBelongsTo
        }

        input UpsertRoleBelongsTo {
            upsert: UpsertRoleInput
        }

        input UpsertRoleInput {
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertUser(input: {
                name: "foo"
                rolesPivot: {
                    upsert: [{
                        role: {
                            upsert: {
                                name: "bar"
                            }
                        }
                    }]
                }
            }) {
                name
                roles {
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertUser' => [
                    'name' => 'foo',
                    'roles' => [
                        [
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertAcrossTwoNestedBelongsToRelationsAndOverrideExistingModel(): void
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
            rolesPivot: UpsertRoleUserPivotBelongsTo
        }

        input UpsertRoleUserPivotBelongsTo {
            upsert: [UpsertRoleUserPivotInput!]
        }

        input UpsertRoleUserPivotInput {
            id: ID
            role: UpsertRoleBelongsTo
        }

        input UpsertRoleBelongsTo {
            upsert: UpsertRoleInput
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
                rolesPivot: {
                    upsert: [{
                        role: {
                            upsert: {
                                name: "bar"
                            }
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
        GRAPHQL);

        $firstUser = User::query()->sole();
        $role = Role::query()->sole();
        $pivot = RoleUserPivot::query()->sole();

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
                rolesPivot: {
                    upsert: [{
                        id: "{$pivot->id}"
                        role: {
                            upsert: {
                                id: "{$role->id}"
                                name: "baz"
                                users: {
                                    sync: ["{$user->id}"] # Here the first User is switching the relationship of the first Role to another User.
                                }
                            }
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

    public function testCreateMultipleBelongsToThatDontExistYet(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type RoleUserPivot {
            id: ID!
            user: User!
            role: Role!
        }

        type User {
            id: ID!
            name: String!
        }

        type Role {
            id: ID!
            name: String!
        }

        type Mutation {
            createRoleUser(
                input: RoleUserInput! @spread
            ): RoleUserPivot @create
        }

        input RoleUserInput {
            id: ID!
            user: UserInput!
            role: RoleInput!
        }

        input UserInput {
            create: CreateUserInput
        }

        input CreateUserInput {
            id: ID!
            name: String!
        }

        input RoleInput {
            create: CreateRoleInput
        }

        input CreateRoleInput {
            id: ID!
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createRoleUser(input: {
                id: "1"
                user: {
                    create: {
                        id: "2"
                        name: "user 1"
                    }
                }
                role: {
                    create: {
                        id: "3",
                        name: "role 1"
                    }
                }
            }) {
                id
                user {
                    id
                    name
                }
                role {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'createRoleUser' => [
                    'id' => '1',
                    'user' => [
                        'id' => '2',
                        'name' => 'user 1',
                    ],
                    'role' => [
                        'id' => '3',
                        'name' => 'role 1',
                    ],
                ],
            ],
        ]);
    }

    public function testCreateMultipleBelongsToThatDontExistYetWithExistingRecords(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type RoleUserPivot {
            id: ID!
            meta: String
            user: User!
            role: Role!
        }

        type User {
            id: ID!
            name: String!
        }

        type Role {
            id: ID!
            name: String!
        }

        type Mutation {
            createRoleUser(
                input: RoleUserInput! @spread
            ): RoleUserPivot @create
        }

        input RoleUserInput {
            id: ID
            meta: String
            user: UserInput!
            role: RoleInput!
        }

        input UserInput {
            create: CreateUserInput
        }

        input CreateUserInput {
            id: ID
            name: String!
        }

        input RoleInput {
            create: CreateRoleInput
        }

        input CreateRoleInput {
            id: ID
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createRoleUser(input: {
                meta: "asdf"
                user: {
                    create: {
                        name: "some username"
                    }
                }
                role: {
                    create: {
                        name: "some rolename"
                    }
                }
            }) {
                id
                meta
                user {
                    id
                    name
                }
                role {
                    id
                    name
                }
            }
        }
        GRAPHQL;

        // This must first create a user, then a role, then attach them to the pivot
        $firstResponse = $this->graphQL($query);

        $firstPivot = RoleUserPivot::query()->sole();
        $firstResponse->assertJson([
            'data' => [
                'createRoleUser' => [
                    'id' => (string) $firstPivot->id,
                    'meta' => 'asdf',
                    'user' => [
                        'id' => (string) $firstPivot->user_id,
                        'name' => 'some username',
                    ],
                    'role' => [
                        'id' => (string) $firstPivot->role_id,
                        'name' => 'some rolename',
                    ],
                ],
            ],
        ]);

        // We should be able to repeat this query and create new entries the same way
        $secondResponse = $this->graphQL($query);

        $secondPivot = RoleUserPivot::query()->whereKeyNot($firstPivot->id)->sole();
        $secondResponse->assertJson([
            'data' => [
                'createRoleUser' => [
                    'id' => (string) $secondPivot->id,
                    'meta' => 'asdf',
                    'user' => [
                        'id' => (string) $secondPivot->user_id,
                        'name' => 'some username',
                    ],
                    'role' => [
                        'id' => (string) $secondPivot->role_id,
                        'name' => 'some rolename',
                    ],
                ],
            ],
        ]);
    }
}
