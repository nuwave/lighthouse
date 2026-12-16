<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Illuminate\Support\Collection;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Tests\DBTestCase;
use Tests\Utils\Models\Activity;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class CountDirectiveDBTest extends DBTestCase
{
    public function testRequiresARelationOrModelArgument(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            tasks: Int @count
        }
        GRAPHQL;

        $this->expectException(DefinitionException::class);
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks
        }
        GRAPHQL);
    }

    public function testCountModel(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            tasks_count: Int @count(model: "Task")
        }
        GRAPHQL;

        factory(Task::class, 3)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks_count
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'tasks_count' => 3,
            ],
        ]);
    }

    public function testCountModelWithScopes(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            completed_tasks: Int @count(model: "Task", scopes: ["completed"])
        }
        GRAPHQL;

        factory(Task::class, 3)->create();
        $completed = factory(Task::class, 2)->make();
        $completed->each(static function (Task $task): void {
            $task->completed_at = now();
            $task->save();
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            completed_tasks
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'completed_tasks' => 2,
            ],
        ]);
    }

    public function testCountRelationAndEagerLoadsTheCount(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            users: [User!] @all
        }

        type User {
            tasks_count: Int @count(relation: "tasks")
        }
        GRAPHQL;

        factory(User::class, 3)->create()
            ->each(static function (User $user, int $index): void {
                $tasks = factory(Task::class, 3 - $index)->make();
                $tasks->each(static function (Task $task) use ($user): void {
                    $task->user()->associate($user);
                    $task->save();
                });
            });

        $this->assertQueryCountMatches(2, function (): void {
            $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            {
                users {
                    tasks_count
                }
            }
            GRAPHQL)->assertExactJson([
                'data' => [
                    'users' => [
                        [
                            'tasks_count' => 3,
                        ],
                        [
                            'tasks_count' => 2,
                        ],
                        [
                            'tasks_count' => 1,
                        ],
                    ],
                ],
            ]);
        });
    }

    public function testCountRelationThatIsNotSuffixedWithCount(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User! @first
        }

        type User {
            tasks: Int @count(relation: "tasks")
        }
        GRAPHQL;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);
        $tasks = factory(Task::class, 3)->make();
        $tasks->each(static function (Task $task) use ($user): void {
            $task->user()->associate($user);
            $task->save();
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'user' => [
                    'tasks' => 3,
                ],
            ],
        ]);
    }

    public function testCountRelationWithScopesApplied(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            user: User @first
        }

        type User {
            completed_tasks: Int! @count(relation: "tasks", scopes: ["completed"])
        }
        GRAPHQL;

        /** @var User $user */
        $user = factory(User::class)->create();
        $tasks = factory(Task::class, 3)->make();
        $tasks->each(static function (Task $task) use ($user): void {
            $task->user()->associate($user);
            $task->save();
        });

        $completedTask = factory(Task::class)->state('completed')->make();
        $this->assertInstanceOf(Task::class, $completedTask);
        $completedTask->user()->associate($user);
        $completedTask->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                completed_tasks
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'user' => [
                    'completed_tasks' => 1,
                ],
            ],
        ]);
    }

    public function testCountPolymorphicRelation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            activity: [Activity!] @all
        }

        type Post {
            id: ID
            images_count: Int @count(relation: "images")
        }

        type Task {
            id: ID
            images_count: Int @count(relation: "images")
        }

        union ActivityContent = Post | Task

        type Activity {
            id: ID
            content: ActivityContent! @morphTo
        }
        GRAPHQL;

        /** @var User $user */
        $user = factory(User::class)->create();

        /** @var Post $post1 */
        $post1 = factory(Post::class)->make();
        $user->posts()->save($post1);

        /** @var Activity $activity1 */
        $activity1 = factory(Activity::class)->make();
        $activity1->user()->associate($user);
        $post1->activity()->save($activity1);

        $post1->images()
            ->saveMany(
                factory(Image::class, 3)->make(),
            );

        /** @var Post $post2 */
        $post2 = factory(Post::class)->make();
        $user->posts()->save($post2);

        /** @var Activity $activity2 */
        $activity2 = factory(Activity::class)->make();
        $activity2->user()->associate($user);
        $post2->activity()->save($activity2);

        $post2->images()
            ->saveMany(
                factory(Image::class, 2)->make(),
            );

        $task = $post1->task;

        /** @var Activity $activity3 */
        $activity3 = factory(Activity::class)->make();
        $activity3->user()->associate($user);
        $task->activity()->save($activity3);

        $task->images()
            ->saveMany(
                factory(Image::class, 4)->make(),
            );

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            activity {
                id
                content {
                    __typename

                    ... on Post {
                        id
                        images_count
                    }

                    ... on Task {
                        id
                        images_count
                    }
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'activity' => [
                    [
                        'id' => '1',
                        'content' => [
                            '__typename' => 'Post',
                            'id' => "{$post1->id}",
                            'images_count' => $post1->images()->count(),
                        ],
                    ],
                    [
                        'id' => '2',
                        'content' => [
                            '__typename' => 'Post',
                            'id' => "{$post2->id}",
                            'images_count' => $post2->images()->count(),
                        ],
                    ],
                    [
                        'id' => '3',
                        'content' => [
                            '__typename' => 'Task',
                            'id' => "{$task->id}",
                            'images_count' => $task->images()->count(),
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testResolveCountByModel(): void
    {
        factory(User::class)->times(3)->create();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            users: Int! @count(model: "User")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users
        }
        GRAPHQL)->assertJson([
            'data' => [
                'users' => 3,
            ],
        ]);
    }

    public function testResolveCountByRelation(): void
    {
        /** @var User $user */
        $user = factory(User::class)->create();

        $user->tasks()->saveMany(
            factory(Task::class)->times(4)->make(),
        );

        $this->be($user);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            taskCount: Int! @count(relation: "tasks")
        }

        type Query {
            user: User @auth
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                taskCount
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'taskCount' => 4,
                ],
            ],
        ]);
    }

    public function testResolveRelationItemsAndCount(): void
    {
        /** @var User $user */
        $user = factory(User::class)->create();

        $tasks = $user->tasks()->saveMany(
            factory(Task::class)->times(2)->make(),
        );
        $this->assertInstanceOf(Collection::class, $tasks);

        $task1 = $tasks[0];
        $this->assertInstanceOf(Task::class, $task1);

        $task2 = $tasks[1];
        $this->assertInstanceOf(Task::class, $task2);

        $this->be($user);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            tasks: [Task!]! @hasMany
            taskCount: Int! @count(relation: "tasks")
        }

        type Task {
            id: ID!
        }

        type Query {
            user: User @auth
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                tasks {
                    id
                }
                taskCount
            }
        }
        GRAPHQL)->assertSimilarJson([
            'data' => [
                'user' => [
                    'tasks' => [
                        [
                            'id' => (string) $task1->id,
                        ],
                        [
                            'id' => (string) $task2->id,
                        ],
                    ],
                    'taskCount' => 2,
                ],
            ],
        ]);
    }

    public function testCountModelWithColumns(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            tasks: Int @count(model: "Task", columns: ["difficulty"])
        }
        GRAPHQL;

        $notNull = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $notNull);
        $notNull->difficulty = null;
        $notNull->save();

        $notNull = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $notNull);
        $notNull->difficulty = 2;
        $notNull->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'tasks' => 1,
            ],
        ]);
    }

    public function testCountModelWithColumnsAndDistinct(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            tasks: Int @count(model: "Task", distinct: true, columns: ["difficulty"])
        }
        GRAPHQL;
        foreach (factory(Task::class, 2)->make() as $task) {
            $this->assertInstanceOf(Task::class, $task);
            $task->difficulty = 1;
            $task->save();
        }

        $other = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $other);
        $other->difficulty = 2;
        $other->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'tasks' => 2,
            ],
        ]);
    }
}
