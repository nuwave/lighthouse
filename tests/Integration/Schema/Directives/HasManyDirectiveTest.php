<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Pagination\PaginationArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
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

    /** @dataProvider rolesPaginationArgs */
    #[DataProvider('rolesPaginationArgs')]
    public function testQueryPaginatedHasManyWithNonUniqueForeignKey(string $paginationArgs): void
    {
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type Post {
            roles: [RoleUser!]! @hasMany(relation: "roles", type: PAGINATOR, {$paginationArgs})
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
                                        'id' => 1,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[0]->id,
                                    ],
                                    [
                                        'id' => 2,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[1]->id,
                                    ],
                                    [
                                        'id' => 3,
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
                                        'id' => 1,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[0]->id,
                                    ],
                                    [
                                        'id' => 2,
                                        'user_id' => $user->id,
                                        'role_id' => $roles[1]->id,
                                    ],
                                    [
                                        'id' => 3,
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

    /** @return iterable<string, array{string}> */
    public static function rolesPaginationArgs(): iterable
    {
        yield 'limited' => ['defaultCount: 10'];
        yield 'unlimited' => ['allowUnlimited: true'];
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

    /** @dataProvider batchloadRelations */
    #[DataProvider('batchloadRelations')]
    public function testQueryHasManyPaginatorAllowUnlimited(bool $batchloadRelations): void
    {
        config(['lighthouse.batchload_relations' => $batchloadRelations]);

        $userWithTasks = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $userWithTasks);

        $tasks = factory(Task::class, 3)->make();
        $userWithTasks->tasks()->saveMany($tasks);

        factory(User::class)->create();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true)
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        paginatorInfo {
                            count
                            hasMorePages
                            lastPage
                            total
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
                    'users' => [
                        [
                            'tasks' => [
                                'paginatorInfo' => [
                                    'count' => 3,
                                    'hasMorePages' => false,
                                    'lastPage' => 1,
                                    'total' => 3,
                                ],
                            ],
                        ],
                        [
                            'tasks' => [
                                'paginatorInfo' => [
                                    'count' => 0,
                                    'hasMorePages' => false,
                                    'lastPage' => 1,
                                    'total' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
            ])
            ->assertJsonCount(3, 'data.users.0.tasks.data')
            ->assertJsonCount(0, 'data.users.1.tasks.data');
    }

    /** @dataProvider orderedTasksDirectives */
    #[DataProvider('orderedTasksDirectives')]
    public function testQueryHasManyPaginatorAllowUnlimitedKeepsOrderOfMultipleParents(string $tasksDirectives, int $expectedUnions): void
    {
        $users = factory(User::class, 2)->create();

        $expectedUsers = [];
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $tasks = factory(Task::class, 3)->make();
            $user->tasks()->saveMany($tasks);

            $expectedUsers[] = [
                'tasks' => [
                    'data' => $tasks
                        ->sortByDesc('id')
                        ->map(static fn (Task $task): array => ['id' => $task->id])
                        ->values()
                        ->all(),
                ],
            ];
        }

        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! {$tasksDirectives}
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'users' => $expectedUsers,
                ],
            ]);

        $this->assertSame($expectedUnions, substr_count(implode("\n", $queries), 'union all'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function orderedTasksDirectives(): iterable
    {
        yield 'single query for all parents' => [
            '@hasMany(type: PAGINATOR, allowUnlimited: true) @orderBy(column: "id", direction: DESC)',
            0,
        ];

        $constrainToParent = self::qualifyTestResolver('constrainToParent');
        yield 'query per parent' => [
            "@hasMany(type: PAGINATOR, allowUnlimited: true) @orderBy(column: \"id\", direction: DESC) @builder(method: \"{$constrainToParent}\")",
            1,
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function constrainToParent(EloquentBuilder $builder, mixed $value, User $user): EloquentBuilder
    {
        return $builder->where('user_id', $user->id);
    }

    public function testQueryHasManyPaginatorAllowUnlimitedCombinesParentsWithEqualConstraints(): void
    {
        $users = factory(User::class, 4)->create();

        $expectedUsers = [];
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $easyTask = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $easyTask);
            $easyTask->difficulty = 1;
            $user->tasks()->save($easyTask);

            $hardTask = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $hardTask);
            $hardTask->difficulty = 9;
            $user->tasks()->save($hardTask);

            $expectedTasks = [['id' => $hardTask->id]];
            if ($user->id % 2 === 0) {
                $expectedTasks[] = ['id' => $easyTask->id];
            }

            $expectedUsers[] = [
                'tasks' => [
                    'data' => $expectedTasks,
                ],
            ];
        }

        $hardTasksOfOddUsers = $this->qualifyTestResolver('hardTasksOfOddUsers');
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true) @orderBy(column: "id", direction: DESC) @builder(method: "{$hardTasksOfOddUsers}")
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'users' => $expectedUsers,
                ],
            ]);

        // One subquery for the odd users, one for the even users
        $this->assertSame(1, substr_count(implode("\n", $queries), 'union all'));
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function hardTasksOfOddUsers(EloquentBuilder $builder, mixed $value, User $user): EloquentBuilder
    {
        return $user->id % 2 === 1
            ? $builder->where('difficulty', '>', 5)
            : $builder;
    }

    /** @dataProvider tasksFieldBuilderDirectives */
    #[DataProvider('tasksFieldBuilderDirectives')]
    public function testQueryHasManyPaginatorAllowUnlimitedLoadsAllParentsInOneQuery(string $fieldBuilderDirectives): void
    {
        $users = factory(User::class, 3)->create();
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $tasks = factory(Task::class, 2)->make();
            $user->tasks()->saveMany($tasks);
        }

        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! @hasMany {$fieldBuilderDirectives}
            tasksPaginated: [Task!]! @hasMany(relation: "tasks", type: PAGINATOR, allowUnlimited: true) {$fieldBuilderDirectives}
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        id
                    }
                }
            }
            GRAPHQL)
            ->assertJsonCount(2, 'data.users.2.tasks');

        $nonPaginatedQueries = $queries;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasksPaginated {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertJsonCount(2, 'data.users.0.tasksPaginated.data')
            ->assertJsonCount(2, 'data.users.1.tasksPaginated.data')
            ->assertJsonCount(2, 'data.users.2.tasksPaginated.data');

        // One query for the users, one for the tasks of all users, just like without pagination
        $paginatedQueries = array_slice($queries, count($nonPaginatedQueries));
        $this->assertCount(2, $paginatedQueries);
        $this->assertSame($nonPaginatedQueries, $paginatedQueries);
    }

    /** @return iterable<string, array{string}> */
    public static function tasksFieldBuilderDirectives(): iterable
    {
        yield 'without field builder directives' => [''];
        yield 'with field builder directives' => ['@orderBy(column: "id")'];

        $createdAfterY2K = self::qualifyTestResolver('createdAfterY2K');
        yield 'with dates that only differ in microseconds' => ["@builder(method: \"{$createdAfterY2K}\")"];
    }

    /**
     * Like now(), the date differs in microseconds on every call, which are not part of the executed query.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function createdAfterY2K(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->where('created_at', '>', Carbon::createStrict(2000)->setMicrosecond(random_int(1, 999999)));
    }

    /** @dataProvider tasksFieldBuilderDirectives */
    #[DataProvider('tasksFieldBuilderDirectives')]
    public function testQueryHasManyPaginatorAllowUnlimitedAppliesLimitToEachParent(string $fieldBuilderDirectives): void
    {
        $users = factory(User::class, 3)->create();
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $tasks = factory(Task::class, 3)->make();
            $user->tasks()->saveMany($tasks);
        }

        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks(foo: Int): [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true, scopes: ["foo"]) {$fieldBuilderDirectives}
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks(foo: 2) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertJsonCount(2, 'data.users.0.tasks.data')
            ->assertJsonCount(2, 'data.users.1.tasks.data')
            ->assertJsonCount(2, 'data.users.2.tasks.data');
    }

    public function testQueryHasManyPaginatorAllowUnlimitedAppliesOffsetToEachParent(): void
    {
        $users = factory(User::class, 2)->create();

        $expectedUsers = [];
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $tasks = factory(Task::class, 3)->make();
            $user->tasks()->saveMany($tasks);

            $secondTask = $tasks->get(1);
            $this->assertInstanceOf(Task::class, $secondTask);

            $expectedUsers[] = [
                'tasks' => [
                    'data' => [
                        ['id' => $secondTask->id],
                    ],
                ],
            ];
        }

        $secondTaskOnly = $this->qualifyTestResolver('secondTaskOnly');
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true) @builder(method: "{$secondTaskOnly}")
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'users' => $expectedUsers,
                ],
            ]);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function secondTaskOnly(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->orderBy('id')->limit(1)->offset(1);
    }

    /** @dataProvider aggregatingTasksBuilders */
    #[DataProvider('aggregatingTasksBuilders')]
    public function testQueryHasManyPaginatorAllowUnlimitedAppliesAggregationToEachParent(string $method): void
    {
        // Disables ONLY_FULL_GROUP_BY, which rejects selecting all columns of tasks along with GROUP BY, HAVING or aggregate functions
        config(['database.connections.' . self::DEFAULT_CONNECTION . '.strict' => false]);
        DB::purge(self::DEFAULT_CONNECTION);

        $users = factory(User::class, 2)->create();

        $expectedUsers = [];
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            // Equal for every parent, so a combined query would group the tasks of all parents together
            $task->difficulty = 1;
            $user->tasks()->save($task);

            $expectedUsers[] = [
                'tasks' => [
                    'data' => [
                        ['id' => $task->id],
                    ],
                ],
            ];
        }

        $aggregatingTasks = $this->qualifyTestResolver($method);
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true) @builder(method: "{$aggregatingTasks}")
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertExactJson([
                'data' => [
                    'users' => $expectedUsers,
                ],
            ]);
    }

    /** @return iterable<string, array{string}> */
    public static function aggregatingTasksBuilders(): iterable
    {
        yield 'GROUP BY' => ['groupedByDifficulty'];
        yield 'HAVING' => ['havingAnyTasks'];
        yield 'aggregate in SELECT' => ['latestTask'];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function groupedByDifficulty(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->groupBy('difficulty');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function havingAnyTasks(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->havingRaw('COUNT(*) > 0');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function latestTask(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->selectRaw('MAX(id) AS id, MAX(user_id) AS user_id');
    }

    /** @dataProvider tasksBuildersQueriedForEachParent */
    #[DataProvider('tasksBuildersQueriedForEachParent')]
    public function testQueryHasManyPaginatorAllowUnlimitedQueriesEachParentSeparately(string $method): void
    {
        $users = factory(User::class, 3)->create();
        foreach ($users as $user) {
            $this->assertInstanceOf(User::class, $user);

            $tasks = factory(Task::class, 2)->make();
            $user->tasks()->saveMany($tasks);
        }

        $tasksBuilder = $this->qualifyTestResolver($method);
        $this->schema = /** @lang GraphQL */ <<<GRAPHQL
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true) @builder(method: "{$tasksBuilder}")
        }

        type Task {
            id: Int!
        }

        type Query {
            users: [User!]! @all
        }
        GRAPHQL;

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertJsonCount(2, 'data.users.0.tasks.data')
            ->assertJsonCount(2, 'data.users.1.tasks.data')
            ->assertJsonCount(2, 'data.users.2.tasks.data');

        // One subquery per user
        $this->assertSame(2, substr_count(implode("\n", $queries), 'union all'));
    }

    /** @return iterable<string, array{string}> */
    public static function tasksBuildersQueriedForEachParent(): iterable
    {
        yield 'raw ORDER BY' => ['newestFirst'];
        yield 'DISTINCT ON' => ['distinctOnDifficulty'];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function newestFirst(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->orderByRaw('id DESC');
    }

    /**
     * Only PostgreSQL supports DISTINCT ON.
     * Other databases ignore the column.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>  $builder
     *
     * @return \Illuminate\Database\Eloquent\Builder<\Tests\Utils\Models\Task>
     */
    public static function distinctOnDifficulty(EloquentBuilder $builder): EloquentBuilder
    {
        return $builder->distinct('difficulty');
    }

    public function testQueryHasManyPaginatorAllowUnlimitedFromConfig(): void
    {
        config(['lighthouse.pagination.allow_unlimited' => true]);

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

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                user {
                    tasks(first: null) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertJsonCount(3, 'data.user.tasks.data');
    }

    public function testThrowsWhenAllowingUnlimitedWithMaxCount(): void
    {
        $this->expectExceptionObject(new DefinitionException('Can not allow unlimited results on User.tasks when the maximum count is 3. Set either `allowUnlimited: false` or `maxCount: null`.'));

        $this->buildSchemaWithPlaceholderQuery(/** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany(type: PAGINATOR, allowUnlimited: true, maxCount: 3)
        }

        type Task {
            id: Int!
        }
        GRAPHQL);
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
                        'id' => 1,
                        'parent' => null,
                    ],
                    [
                        'id' => 2,
                        'parent' => [
                            'id' => 1,
                            'parent' => null,
                        ],
                    ],
                    [
                        'id' => 3,
                        'parent' => [
                            'id' => 2,
                            'parent' => [
                                'id' => 1,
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
}
