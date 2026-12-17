<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Nuwave\Lighthouse\Exceptions\DefinitionException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class WithCountDirectiveTest extends DBTestCase
{
    public function testEagerLoadsRelationCount(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            users: [User!] @all
        }

        type User {
            tasksCountLoaded: Boolean!
                @withCount(relation: "tasks")
                @method
        }
        GRAPHQL;

        factory(User::class, 3)->create()
            ->each(static function (User $user): void {
                $tasks = factory(Task::class, 3)->make();
                $tasks->each(static function (Task $task) use ($user): void {
                    $task->user()->associate($user);
                    $task->save();
                });
            });

        $this->assertQueryCountMatches(2, function (): void {
            $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasksCountLoaded
                }
            }
            GRAPHQL)->assertExactJson([
                'data' => [
                    'users' => [
                        [
                            'tasksCountLoaded' => true,
                        ],
                        [
                            'tasksCountLoaded' => true,
                        ],
                        [
                            'tasksCountLoaded' => true,
                        ],
                    ],
                ],
            ]);
        });
    }

    public function testEagerLoadsRelationCountOntoEveryInstanceOfTheSameModel(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            role: Role @first
        }

        type Role {
            users: [User!]! @belongsToMany
        }

        type User {
            tasksCountLoaded: Boolean!
                @withCount(relation: "tasks")
                @method
        }
        GRAPHQL;

        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $role->users()->attach($user, ['meta' => 'first']);
        $role->users()->attach($user, ['meta' => 'second']);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            role {
                users {
                    tasksCountLoaded
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'role' => [
                    'users' => [
                        [
                            'tasksCountLoaded' => true,
                        ],
                        [
                            'tasksCountLoaded' => true,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testFailsToEagerLoadRelationCountWithoutRelation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            users: [User!] @all
        }

        type User {
            name: String! @withCount
        }
        GRAPHQL;

        factory(User::class)->create();

        $this->expectException(DefinitionException::class);
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users {
                name
            }
        }
        GRAPHQL);
    }

    /** @dataProvider tasksLoadedAndTaskCountSelectionOrders */
    #[DataProvider('tasksLoadedAndTaskCountSelectionOrders')]
    public function testLoadsCountSeparatelyFromTheSameRelation(string $query): void
    {
        $this->mockResolver(static fn (User $user): mixed => $user->getAttribute('tasks_count'));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User! @first
        }

        type User {
            tasksLoaded: Boolean! @with(relation: "tasks") @method
            taskCount: Int! @withCount(relation: "tasks") @mock
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        foreach (factory(Task::class, 2)->make() as $task) {
            $this->assertInstanceOf(Task::class, $task);
            $task->user()->associate($user);
            $task->save();
        }

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'user' => [
                    'tasksLoaded' => true,
                    'taskCount' => 2,
                ],
            ],
        ]);
    }

    /** @return iterable<array{string}> */
    public static function tasksLoadedAndTaskCountSelectionOrders(): iterable
    {
        yield 'relation first' => [/** @lang GraphQL */ '{ user { tasksLoaded taskCount } }'];
        yield 'count first' => [/** @lang GraphQL */ '{ user { taskCount tasksLoaded } }'];
    }

    /** @dataProvider completedCountAndAllCountSelectionOrders */
    #[DataProvider('completedCountAndAllCountSelectionOrders')]
    public function testResolvesFromOwnCountWhenAnotherFieldCountsTheSameRelation(string $query): void
    {
        $this->mockResolver(static fn (User $user): mixed => $user->getAttribute('tasks_count'));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User! @first
        }

        type User {
            completedCount: Int! @withCount(relation: "tasks", scopes: ["completed"]) @mock
            allCount: Int! @count(relation: "tasks")
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        foreach ([now(), null] as $completedAt) {
            $task = factory(Task::class)->make();
            $this->assertInstanceOf(Task::class, $task);
            $task->completed_at = $completedAt;
            $task->user()->associate($user);
            $task->save();
        }

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'user' => [
                    'completedCount' => 1,
                    'allCount' => 2,
                ],
            ],
        ]);
    }

    /** @return iterable<array{string}> */
    public static function completedCountAndAllCountSelectionOrders(): iterable
    {
        yield 'scoped first' => [/** @lang GraphQL */ '{ user { completedCount allCount } }'];
        yield 'unscoped first' => [/** @lang GraphQL */ '{ user { allCount completedCount } }'];
    }
}
