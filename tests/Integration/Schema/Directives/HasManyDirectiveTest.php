<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Pagination\PaginationArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Comment;
use Tests\Utils\Models\Location;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\RoleUserPivot;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;
use Tests\Utils\Policies\UserPolicy;

final class HasManyDirectiveTest extends DBTestCase
{
    public function testQueryHasManyRelationship(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany
        }

        type Task {
            id: Int
            foo: String
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $ignoredViaGlobalScope = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $ignoredViaGlobalScope);
        $ignoredViaGlobalScope->name = Task::CLEANING;
        $user->tasks()->save($ignoredViaGlobalScope);

        $tasksWithoutGlobalScope = $user
            ->tasks()
            ->withoutGlobalScope('no_cleaning')
            ->count();
        $this->assertSame(4, $tasksWithoutGlobalScope);

        // Ensure global scopes are respected here
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks {
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(3, 'data.user.tasks');
    }

    public function testHasManyWithRenamedModel(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            foos: [Foo!]! @hasMany(relation: "tasks")
        }

        type Foo @model(class: "Task") {
            id: Int
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                foos {
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(3, 'data.user.foos');
    }

    public function testQueryHasManyWithCondition(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks(
                id: ID! @eq
            ): [Task!]! @hasMany
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User! @first
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $firstTask = $tasks->first();
        $this->assertInstanceOf(Task::class, $firstTask);

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query ($id: ID!) {
                user {
                    tasks(id: $id) {
                        id
                    }
                }
            }
            GRAPHQL, [
                'id' => $firstTask->id,
            ])
            ->assertJsonCount(1, 'data.user.tasks');
    }

    public function testQueryHasManyWithConditionInDifferentAliases(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks(
                id: ID! @eq
            ): [Task!]! @hasMany
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);

        $tasks1 = factory(Task::class, 3)->make();
        $user1->tasks()->saveMany($tasks1);

        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $tasks2 = factory(Task::class, 3)->make();
        $user2->tasks()->saveMany($tasks2);

        $firstTask = $tasks1->first();
        $this->assertInstanceOf(Task::class, $firstTask);

        $lastTask = $tasks2->last();
        $this->assertInstanceOf(Task::class, $lastTask);

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query ($firstId: ID!, $lastId: ID!) {
                users {
                    firstTasks: tasks(id: $firstId) {
                        id
                    }
                    lastTasks: tasks(id: $lastId) {
                        id
                    }
                }
            }
            GRAPHQL, [
                'firstId' => $firstTask->id,
                'lastId' => $lastTask->id,
            ])
            ->assertExactJson([
                'data' => [
                    'users' => [
                        [
                            'firstTasks' => [
                                [
                                    'id' => $firstTask->id,
                                ],
                            ],
                            'lastTasks' => [],
                        ],
                        [
                            'firstTasks' => [],
                            'lastTasks' => [
                                [
                                    'id' => $lastTask->id,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function testQueryPaginatedHasManyWithConditionInDifferentAliases(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks(
                id: ID! @eq
            ): [Task!]! @hasMany(type: PAGINATOR, defaultCount: 10)
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $user1 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user1);

        $tasks1 = factory(Task::class, 3)->make();
        $user1->tasks()->saveMany($tasks1);

        $user2 = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user2);

        $tasks2 = factory(Task::class, 3)->make();
        $user2->tasks()->saveMany($tasks2);

        $firstTask = $tasks1->first();
        $this->assertInstanceOf(Task::class, $firstTask);

        $lastTask = $tasks2->last();
        $this->assertInstanceOf(Task::class, $lastTask);

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query ($firstId: ID!, $lastId: ID!) {
                users {
                    firstTasks: tasks(id: $firstId) {
                        data {
                            id
                        }
                    }
                    lastTasks: tasks(id: $lastId) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL, [
                'firstId' => $firstTask->id,
                'lastId' => $lastTask->id,
            ])
            ->assertExactJson([
                'data' => [
                    'users' => [
                        [
                            'firstTasks' => [
                                'data' => [
                                    [
                                        'id' => $firstTask->id,
                                    ],
                                ],
                            ],
                            'lastTasks' => [
                                'data' => [],
                            ],
                        ],
                        [
                            'firstTasks' => [
                                'data' => [],
                            ],
                            'lastTasks' => [
                                'data' => [
                                    [
                                        'id' => $lastTask->id,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function testQueryPaginatedHasManyFirst0(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            tasks: [Task!]! @hasMany(type: PAGINATOR)
        }

        type Task {
            id: ID!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasksCount = 3;
        $tasks = factory(Task::class, $tasksCount)->make();
        $user->tasks()->saveMany($tasks);

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    id
                    tasks(first: 0) {
                        paginatorInfo {
                            total
                        }
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'users' => [
                        [
                            'id' => (string) $user->id,
                            'tasks' => [
                                'paginatorInfo' => [
                                    'total' => $tasksCount,
                                ],
                                'data' => [],
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function testQueryPaginatedHasManyOnEveryInstanceOfTheSameModel(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Role {
            users: [User!]! @belongsToMany
        }

        type User {
            id: ID!
            tasks: [Task!]! @hasMany(type: PAGINATOR)
        }

        type Task {
            id: ID!
        }

        type Query {
            role: Role @first
        }
        GRAPHQL;

        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $userWithTask = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithTask);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $userWithTask->tasks()->save($task);

        $userWithoutTasks = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithoutTasks);

        foreach ([$userWithTask, $userWithoutTasks] as $user) {
            $role->users()->attach($user, ['meta' => 'first']);
            $role->users()->attach($user, ['meta' => 'second']);
        }

        $withTask = [
            'id' => (string) $userWithTask->id,
            'tasks' => [
                'paginatorInfo' => [
                    'total' => 1,
                ],
                'data' => [
                    [
                        'id' => (string) $task->id,
                    ],
                ],
            ],
        ];
        $withoutTasks = [
            'id' => (string) $userWithoutTasks->id,
            'tasks' => [
                'paginatorInfo' => [
                    'total' => 0,
                ],
                'data' => [],
            ],
        ];

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                role {
                    users {
                        id
                        tasks(first: 10) {
                            paginatorInfo {
                                total
                            }
                            data {
                                id
                            }
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'role' => [
                        'users' => [
                            $withTask,
                            $withTask,
                            $withoutTasks,
                            $withoutTasks,
                        ],
                    ],
                ],
            ]);

        // One subquery per distinct user, not one per instance
        $this->assertSame(1, substr_count(implode("\n", $queries), 'union all'));
    }

    public function testQueryPaginatedHasManyWithNonUniqueForeignKey(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            roles: [RoleUser!]! @hasMany(relation: "roles", type: PAGINATOR, defaultCount: 10)
        }

        type RoleUser {
            id: Int!
            user_id: Int!
            role_id: Int!
        }

        type Query {
            posts: [Post!]! @all
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $posts = factory(Post::class, 2)->make();
        foreach ($posts as $post) {
            $this->assertInstanceOf(Post::class, $post);
            $post->user()->associate($user);
            $post->save();
        }

        $this->assertCount(2, $user->posts);

        $roles = factory(Role::class, 3)->make();
        foreach ($roles as $role) {
            $this->assertInstanceOf(Role::class, $role);
            $user->roles()->save($role);
        }

        $this->assertCount(3, $user->roles);

        $pivots = RoleUserPivot::query()->orderBy('id')->get();

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query {
                posts {
                    roles {
                        data {
                            id
                            user_id
                            role_id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'posts' => [
                        [
                            'roles' => [
                                'data' => [
                                    [
                                        'id' => $pivots[0]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[0]->id,
                                    ],
                                    [
                                        'id' => $pivots[1]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[1]->id,
                                    ],
                                    [
                                        'id' => $pivots[2]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[2]->id,
                                    ],
                                ],
                            ],
                        ],
                        [
                            'roles' => [
                                'data' => [
                                    [
                                        'id' => $pivots[0]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[0]->id,
                                    ],
                                    [
                                        'id' => $pivots[1]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[1]->id,
                                    ],
                                    [
                                        'id' => $pivots[2]->id,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[2]->id,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function testCallsScopeWithResolverArgs(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks(foo: Int): [Task!]! @hasMany(scopes: ["foo"])
        }

        type Task {
            id: Int
            foo: String
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(foo: 2) {
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(2, 'data.user.tasks');
    }

    /** @dataProvider batchloadRelations */
    #[DataProvider('batchloadRelations')]
    public function testQueryHasManyPaginator(bool $batchloadRelations): void
    {
        config(['lighthouse.batchload_relations' => $batchloadRelations]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $user->posts()->saveMany(
            factory(Post::class, 3)->make(),
        );

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR)
            posts: [Post!]! @hasMany(type: SIMPLE)
        }

        type Task {
            id: Int!
        }

        type Post {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                user {
                    tasks(first: 2) {
                        paginatorInfo {
                            count
                            hasMorePages
                            total
                        }
                        data {
                            id
                        }
                    }
                    posts(first: 5) {
                        paginatorInfo {
                            count
                        }
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertJson([
                'data' => [
                    'user' => [
                        'tasks' => [
                            'paginatorInfo' => [
                                'count' => 2,
                                'hasMorePages' => true,
                                'total' => 3,
                            ],
                        ],
                        'posts' => [
                            'paginatorInfo' => [
                                'count' => 3,
                            ],
                        ],
                    ],
                ],
            ])
            ->assertJsonCount(2, 'data.user.tasks.data')
            ->assertJsonCount(3, 'data.user.posts.data');
    }

    public function testDoesNotRequireModelClassForPaginatedHasMany(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [NotTheModelNameTask!]! @hasMany(type: PAGINATOR)
        }

        type NotTheModelNameTask {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 2) {
                    paginatorInfo {
                        count
                        hasMorePages
                        total
                    }
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        'paginatorInfo' => [
                            'count' => 2,
                            'hasMorePages' => true,
                            'total' => 3,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(2, 'data.user.tasks.data');
    }

    public function testPaginatorTypeIsLimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, maxCount: 3)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                user {
                    tasks(first: 5) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertGraphQLErrorMessage(PaginationArgs::requestedTooManyItems(3, 5));
    }

    public function testPaginatorTypeIsUnlimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, maxCount: null)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                user {
                    tasks(first: 5) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertGraphQLErrorFree();
    }

    public function testRejectsPaginationWithNegativeCount(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID
            tasks: [Task!] @hasMany(type: PAGINATOR)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                user {
                    id
                    tasks(first: -1) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertGraphQLErrorMessage(PaginationArgs::requestedLessThanZeroItems(-1));
    }

    public function testRelayTypeIsLimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: CONNECTION, maxCount: 3)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 5) {
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(3, 5),
            $result->json('errors.0.message'),
        );
    }

    public function testPaginatorTypeIsLimitedToMaxCountFromConfig(): void
    {
        config(['lighthouse.pagination.max_count' => 2]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 3) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(2, 3),
            $result->json('errors.0.message'),
        );
    }

    public function testRelayTypeIsLimitedToMaxCountFromConfig(): void
    {
        config(['lighthouse.pagination.max_count' => 2]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: CONNECTION)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 3) {
                    edges {
                        node {
                           id
                       }
                   }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(2, 3),
            $result->json('errors.0.message'),
        );
    }

    public function testQueryHasManyPaginatorWithADefaultCount(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, defaultCount: 2)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks {
                    paginatorInfo {
                        count
                        hasMorePages
                        total
                    }
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        'paginatorInfo' => [
                            'count' => 2,
                            'hasMorePages' => true,
                            'total' => 3,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(2, 'data.user.tasks.data');
    }

    public function testQueryHasManyRelayConnection(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: CONNECTION)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 2) {
                    pageInfo {
                        hasNextPage
                    }
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        'pageInfo' => [
                            'hasNextPage' => true,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(2, 'data.user.tasks.edges');
    }

    public function testQueryHasManyRelayConnectionWithADefaultCount(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: CONNECTION, defaultCount: 2)
        }

        type Task {
            id: Int!
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks {
                    pageInfo {
                        hasNextPage
                    }
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        'pageInfo' => [
                            'hasNextPage' => true,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(2, 'data.user.tasks.edges');
    }

    public function testQueryHasManyNestedRelationships(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: CONNECTION)
        }

        type Task {
            id: Int!
            user: User @belongsTo
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 2) {
                    pageInfo {
                        hasNextPage
                    }
                    edges {
                        node {
                            id
                            user {
                                tasks(first: 2) {
                                    edges {
                                        node {
                                            id
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        'pageInfo' => [
                            'hasNextPage' => true,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(2, 'data.user.tasks.edges')
            ->assertJsonCount(2, 'data.user.tasks.edges.0.node.user.tasks.edges');
    }

    public function testQueryHasManySelfReferencingRelationships(): void
    {
        $post1 = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post1);

        $post2 = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post2);
        $post2->parent()->associate($post1);
        $post2->save();

        $post3 = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post3);
        $post3->parent()->associate($post2);
        $post3->save();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: Int!
            parent: Post @belongsTo
        }

        type Query {
            posts: [Post!]! @all
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts {
                id
                parent {
                    id
                    parent {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'posts' => [
                    [
                        'id' => $post1->id,
                        'parent' => null,
                    ],
                    [
                        'id' => $post2->id,
                        'parent' => [
                            'id' => $post1->id,
                            'parent' => null,
                        ],
                    ],
                    [
                        'id' => $post3->id,
                        'parent' => [
                            'id' => $post2->id,
                            'parent' => [
                                'id' => $post1->id,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testQueryHasManyPaginatorBeforeQuery(): void
    {
        // BeforeQuery
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: Int!
            tasks: [Task!]! @hasMany(type: PAGINATOR)
        }

        type Task {
            id: Int!
        }

        type Query {
            user(id: ID! @eq): User @find
            tasks: [Task!]! @paginate
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks(first: 2) {
                data {
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(2, 'data.tasks.data');
    }

    public function testQueryHasManyPaginatorAfterQuery(): void
    {
        // AfterQuery
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user(id: ID! @eq): User @find
            tasks: [Task!]! @paginate
        }

        type User {
            id: Int!
            tasks: [Task!]! @hasMany(type: PAGINATOR)
        }

        type Task {
            id: Int!
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks(first: 2) {
                data{
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(2, 'data.tasks.data');
    }

    public function testQueryHasManyNoTypePaginator(): void
    {
        // AfterQuery
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user(id: ID! @eq): User @find
            tasks: [Task!]! @paginate
        }

        type User {
            id: Int!
            tasks: [Task!]! @hasMany
        }

        type Task {
            id: Int!
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks(first: 2) {
                data{
                    id
                }
            }
        }
        GRAPHQL)->assertJsonCount(2, 'data.tasks.data');
    }

    public function testHasManyWithModelAndPaginatedRelation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR) @can(ability: "adminOnly")
        }

        type Task @model {
            id: Int
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = UserPolicy::ADMIN;
        $user->save();

        $this->be($user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks(first: 3) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJsonCount(3, 'data.user.tasks.data');
    }

    public function testHasManyWithRenamedModelAndPaginatedRelation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            foos: [Foo!]! @hasMany(type: PAGINATOR, relation: "tasks") @can(ability: "adminOnly")
        }

        type Foo @model(class: "Task") {
            id: Int
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = UserPolicy::ADMIN;
        $user->save();

        $this->be($user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                foos(first: 3) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJsonCount(3, 'data.user.foos.data');
    }

    public function testHasManyWithRenamedModelAndConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            foos: [Foo!]! @hasMany(type: CONNECTION, relation: "tasks") @can(ability: "adminOnly")
        }

        type Foo @model(class: "Task") {
            id: Int
        }

        type Query {
            user: User @first
        }
        GRAPHQL;

        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = UserPolicy::ADMIN;
        $user->save();

        $this->be($user);

        $tasks = factory(Task::class, 3)->make();
        $user->tasks()->saveMany($tasks);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                foos(first: 3) {
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJsonCount(3, 'data.user.foos.edges');
    }

    /** @return iterable<array{bool}> */
    public static function batchloadRelations(): iterable
    {
        yield [true];
        yield [false];
    }

    public function testUsesEdgeTypeForRelayConnections(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany (
                type: CONNECTION
                edgeType: "TaskEdge"
            )
        }

        type Task {
            id: Int
            foo: String
        }

        type TaskEdge {
            cursor: String!
            node: Task!
        }

        type Query {
            user: User @auth
        }
        GRAPHQL;

        $expectedConnectionName = 'TaskEdgeConnection';

        $this->assertNotEmpty(
            $this->introspectType($expectedConnectionName),
        );

        $user = $this->introspectType('User');
        $this->assertNotNull($user);

        /** @var array<string, mixed> $user */
        $tasks = Arr::first(
            $user['fields'],
            static fn (array $field): bool => $field['name'] === 'tasks',
        );
        $this->assertSame(
            $expectedConnectionName,
            $tasks['type']['ofType']['name'] ?? 0,
        );
    }

    public function testThrowsErrorWithUnknownTypeArg(): void
    {
        $this->expectExceptionObject(new DefinitionException('Found invalid pagination type: foo'));

        $this->buildSchemaWithPlaceholderQuery(/** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks(first: Int! after: Int): [Task!]! @hasMany(type: "foo")
        }

        type Task {
            foo: String
        }
        GRAPHQL);
    }

    /** @dataProvider fieldFiltersAndSelectionOrders */
    #[DataProvider('fieldFiltersAndSelectionOrders')]
    public function testAppliesFieldFilterWhenAnotherFieldLoadsTheSameRelation(string $filter, string $query): void
    {
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type Query {
            user: User! @first
        }

        type User {
            tasksLoaded: Boolean! @with(relation: "tasks") @method
            allTasks: [Task!]! @hasMany(relation: "tasks")
            visibleTasks: [Task!]! @hasMany(relation: "tasks") {$filter}
        }

        type Task {
            name: String!
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        foreach (['visible', 'hidden'] as $name) {
            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            $task->name = $name;
            $task->user()->associate($user);
            $task->save();
        }

        $this->graphQL($query)->assertSimilarJson([
            'data' => [
                'user' => [
                    'tasksLoaded' => true,
                    'allTasks' => [
                        ['name' => 'visible'],
                        ['name' => 'hidden'],
                    ],
                    'visibleTasks' => [
                        ['name' => 'visible'],
                    ],
                ],
            ],
        ]);
    }

    /** @return iterable<array{string, string}> */
    public static function fieldFiltersAndSelectionOrders(): iterable
    {
        $visibleTasksBuilder = self::qualifyTestResolver('visibleTasks');
        $builder = "@builder(method: \"{$visibleTasksBuilder}\")";

        yield '@where, @with first' => ['@where(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { tasksLoaded visibleTasks { name } allTasks { name } } }'];
        yield '@where, unfiltered @hasMany first' => ['@where(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { allTasks { name } visibleTasks { name } tasksLoaded } }'];
        yield '@where, filtered @hasMany first' => ['@where(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { visibleTasks { name } tasksLoaded allTasks { name } } }'];
        yield '@eq, @with first' => ['@eq(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { tasksLoaded visibleTasks { name } allTasks { name } } }'];
        yield '@eq, unfiltered @hasMany first' => ['@eq(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { allTasks { name } visibleTasks { name } tasksLoaded } }'];
        yield '@eq, filtered @hasMany first' => ['@eq(key: "name", value: "visible")', /** @lang GraphQL */ '{ user { visibleTasks { name } tasksLoaded allTasks { name } } }'];
        yield '@builder, @with first' => [$builder, /** @lang GraphQL */ '{ user { tasksLoaded visibleTasks { name } allTasks { name } } }'];
        yield '@builder, unfiltered @hasMany first' => [$builder, /** @lang GraphQL */ '{ user { allTasks { name } visibleTasks { name } tasksLoaded } }'];
        yield '@builder, filtered @hasMany first' => [$builder, /** @lang GraphQL */ '{ user { visibleTasks { name } tasksLoaded allTasks { name } } }'];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function visibleTasks(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->where('name', 'visible');
    }

    /** @dataProvider ownAndAllCommentsSelectionOrders */
    #[DataProvider('ownAndAllCommentsSelectionOrders')]
    public function testAppliesWhereAuthWhenAnotherFieldLoadsTheSameRelation(string $query): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            post: Post! @first
        }

        type Post {
            allComments: [Comment!]! @hasMany(relation: "comments")
            ownComments: [Comment!]! @hasMany(relation: "comments") @whereAuth(relation: "user")
        }

        type Comment {
            comment: String!
        }
        GRAPHQL;

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);

        $me = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $me);

        $other = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $other);

        foreach (['mine' => $me, 'other' => $other] as $text => $author) {
            $comment = factory(Comment::class)->make();
            $this->assertInstanceOf(Comment::class, $comment);
            $comment->comment = $text;
            $comment->post()->associate($post);
            $comment->user()->associate($author);
            $comment->save();
        }

        $this->be($me);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'post' => [
                    'allComments' => [
                        ['comment' => 'mine'],
                        ['comment' => 'other'],
                    ],
                    'ownComments' => [
                        ['comment' => 'mine'],
                    ],
                ],
            ],
        ]);
    }

    /** @return iterable<array{string}> */
    public static function ownAndAllCommentsSelectionOrders(): iterable
    {
        yield 'unfiltered first' => [/** @lang GraphQL */ '{ post { allComments { comment } ownComments { comment } } }'];
        yield 'filtered first' => [/** @lang GraphQL */ '{ post { ownComments { comment } allComments { comment } } }'];
    }

    /** @dataProvider protectedTasksDirectives */
    #[DataProvider('protectedTasksDirectives')]
    public function testAppliesFieldFilterWhenAProtectedFieldLoadsTheSameRelation(string $protection): void
    {
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type Query {
            users: [User!]! @all
        }

        type User {
            tasks: [Task!] @hasMany {$protection}
            easyTasks: [Task!]! @hasMany(relation: "tasks") @where(key: "difficulty", value: 1)
        }

        type Task {
            name: String!
        }
        GRAPHQL;

        Gate::define('viewOwnTasks', static fn (User $viewer, User $owner): bool => $viewer->is($owner));
        Gate::define('never', static fn (): bool => false);

        $alice = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $alice);

        $bob = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $bob);

        foreach (['alice easy' => [$alice, 1], 'alice hard' => [$alice, 2], 'bob easy' => [$bob, 1], 'bob hard' => [$bob, 2]] as $name => [$user, $difficulty]) {
            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            $task->name = $name;
            $task->difficulty = $difficulty;
            $task->user()->associate($user);
            $task->save();
        }

        $this->be($alice);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users {
                tasks {
                    name
                }
                easyTasks {
                    name
                }
            }
        }
        GRAPHQL)
            ->assertJsonPath('data.users.0.easyTasks', [['name' => 'alice easy']])
            ->assertJsonPath('data.users.1.tasks', null)
            ->assertJsonPath('data.users.1.easyTasks', [['name' => 'bob easy']]);
    }

    /** @return iterable<array{string}> */
    public static function protectedTasksDirectives(): iterable
    {
        yield '@canRoot allows only the own tasks' => ['@canRoot(ability: "viewOwnTasks")'];
        yield '@canResolved denies all tasks after resolving' => ['@canResolved(ability: "never")'];
    }

    public function testSharesBatchBetweenAliasesOfAFilteredField(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            users: [User!]! @all
        }

        type User {
            visibleTasks: [Task!]! @hasMany(relation: "tasks") @where(key: "name", value: "visible")
        }

        type Task {
            name: String!
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        foreach (['visible', 'hidden'] as $name) {
            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            $task->name = $name;
            $task->user()->associate($user);
            $task->save();
        }

        $this->trackQueries();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users {
                first: visibleTasks {
                    name
                }
                second: visibleTasks {
                    name
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    [
                        'first' => [
                            ['name' => 'visible'],
                        ],
                        'second' => [
                            ['name' => 'visible'],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertQueryCountMatches(2);
    }

    public function testAppliesFieldFilterWhenAliasesSpellOutItsParentTypeAndField(): void
    {
        $this->mockResolver(static fn (User $user): User => $user);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User! @first
        }

        type User {
            self: User! @mock
            tasks: [Task!]! @hasMany
            visibleTasks: [Task!]! @hasMany(relation: "tasks") @where(key: "name", value: "visible")
        }

        type Task {
            name: String!
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        foreach (['visible', 'hidden'] as $name) {
            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            $task->name = $name;
            $task->user()->associate($user);
            $task->save();
        }

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                User: self {
                    visibleTasks: self {
                        tasks {
                            name
                        }
                    }
                }
                visibleTasks {
                    name
                }
            }
        }
        GRAPHQL)->assertJsonPath('data.user.visibleTasks', [['name' => 'visible']]);
    }

    public function testSeparatesBatchesOfNestedSelectionsWithAndWithoutArgs(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            locations: [Location!]! @all
        }

        type Location {
            id: Int!
            children(id: Int @eq): [Location!]! @hasMany @where(key: "id", operator: ">", value: 0)
        }
        GRAPHQL;

        $root = factory(Location::class)->create();
        $this->assertInstanceOf(Location::class, $root);

        $child = factory(Location::class)->make();
        $this->assertInstanceOf(Location::class, $child);
        $child->parent()->associate($root);
        $child->save();

        $grandchild = factory(Location::class)->make();
        $this->assertInstanceOf(Location::class, $grandchild);
        $grandchild->parent()->associate($child);
        $grandchild->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query ($childId: Int!) {
                locations {
                    c: children(id: $childId) {
                        c: children {
                            id
                        }
                    }
                }
            }
            GRAPHQL, [
            'childId' => $child->id,
        ])
            ->assertGraphQLErrorFree()
            ->assertJsonPath('data.locations.0.c.0.c', [['id' => $grandchild->id]]);
    }
}
