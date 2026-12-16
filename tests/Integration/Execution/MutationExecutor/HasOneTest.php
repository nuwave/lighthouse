<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Task;

final class HasOneTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID!
        name: String!
        post: Post @hasOne
    }

    type Post {
        id: ID!
        title: String!
        body: String!
    }

    type Mutation {
        createTask(input: CreateTaskInput! @spread): Task @create
        updateTask(input: UpdateTaskInput! @spread): Task @update
        upsertTask(input: UpsertTaskInput! @spread): Task @upsert
    }

    input CreateTaskInput {
        name: String!
        post: CreatePostRelation
    }

    input CreatePostRelation {
        create: CreatePostInput
        upsert: UpsertPostInput
    }

    input CreatePostInput {
        title: String!
    }

    input UpdateTaskInput {
        id: ID!
        name: String
        post: UpdatePostHasOne
        postTitle: UpdatePostHasOne
    }

    input UpdatePostHasOne {
        create: CreatePostInput
        update: UpdatePostInput
        upsert: UpsertPostInput
        delete: ID
    }

    input UpdatePostInput {
        id: ID!
        title: String
    }

    input UpsertTaskInput {
        id: ID
        name: String
        post: UpsertPostHasOne
        postTitle: UpsertPostHasOne
    }

    input UpsertPostHasOne {
        create: CreatePostInput
        update: UpdatePostInput
        upsert: UpsertPostInput
        delete: ID
    }

    input UpsertPostInput {
        id: ID
        title: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testCreateWithNewHasOne(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                post: {
                    create: {
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $post = Post::query()->sole();

        $response->assertJson([
            'data' => [
                'createTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertWithNewHasOne(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                post: {
                    upsert: {
                        id: 2
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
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
                    'post' => [
                        'id' => '2',
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testCreateUsingUpsertWithNewHasOne(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 2
                name: "foo"
                post: {
                    upsert: {
                        id: 3
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '2',
                    'name' => 'foo',
                    'post' => [
                        'id' => '3',
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertHasOneWithoutID(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                post: {
                    upsert: {
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $post = Post::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertHasOneWithIDNull(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                post: {
                    upsert: {
                        id: null
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $post = Post::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateTask(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    create: null
                    update: null
                    upsert: null
                    delete: null
                }
            }) {
                name
                post {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateTask' => [
                    'name' => 'foo',
                    'post' => null,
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
    public function testUpdateWithNewHasOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    create: {
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL);

        $post = Post::query()->sole();
        $response->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testCreateHasOneWhenAlreadyExists(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    create: {
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot create a related model: a Post already exists for this Task. Use upsert to modify the existing model.');

        $this->assertSame(1, Post::count());
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpdateHasOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    update: {
                        id: {$post->id}
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertHasOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    upsert: {
                        id: {$post->id}
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingHasOneWithoutID(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    upsert: {
                        title: "bar"
                    }
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => [
                        'id' => (string) $post->id,
                        'title' => 'bar',
                    ],
                ],
            ],
        ]);

        // Assert that the existing post was updated, not a new one created
        $this->assertSame(1, Post::count());
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingHasOneWithNewID(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $nonExistingPostID = $post->id + 1;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    upsert: {
                        id: {$nonExistingPostID}
                        title: "bar"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage("Cannot upsert a related model: the Post of this Task has a different ID than {$nonExistingPostID}. To modify the Post, omit the ID or use its own. To replace it, delete it in a separate mutation first, then create the new one.");

        $this->assertSame(1, Post::count());
        $this->assertNotSame('bar', $post->refresh()->title);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingHasOneWithIDInOtherForm(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    upsert: {
                        id: "01"
                        title: "bar"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot upsert a related model: the Post of this Task has a different ID than 01. To modify the Post, omit the ID or use its own. To replace it, delete it in a separate mutation first, then create the new one.');

        $this->assertNotSame('bar', $post->refresh()->title);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingHasOneThroughProjectedRelation(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                postTitle: {
                    upsert: {
                        id: {$post->id}
                        title: "bar"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->assertSame(1, Post::count());
        $this->assertSame('bar', $post->refresh()->title);
    }

    public function testUpsertExistingHasOneWithNestedIDArgument(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
        }

        type Mutation {
            updateTask(input: UpdateTaskInput! @spread): Task @update
        }

        input UpdateTaskInput {
            id: ID!
            post: UpdatePostHasOne
        }

        input UpdatePostHasOne {
            upsert: UpsertPostInput
        }

        input UpsertPostInput {
            id: PostIDOperations @nest
            title: String
        }

        input PostIDOperations {
            title: String
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateTask(input: {
                id: {$task->id}
                post: {
                    upsert: {
                        id: {
                            title: "ignored"
                        }
                        title: "bar"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->assertSame(1, Post::count());
        $this->assertSame('bar', $post->refresh()->title);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingHasOneWithIDOfOtherParentsChild(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $post = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $otherTask = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $otherTask);
        $otherTasksPost = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $otherTasksPost);
        $otherTask->post()->save($otherTasksPost);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    upsert: {
                        id: {$otherTasksPost->id}
                        title: "bar"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage("Cannot upsert a related model: the Post of this Task has a different ID than {$otherTasksPost->id}. To modify the Post, omit the ID or use its own. To replace it, delete it in a separate mutation first, then create the new one.");

        $otherTasksPost->refresh();
        $this->assertSame($otherTask->id, $otherTasksPost->task_id);
        $this->assertNotSame('bar', $otherTasksPost->title);
        $this->assertNotSame('bar', $post->refresh()->title);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndDeleteHasOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);
        $task->post()->save($post);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                post: {
                    delete: {$post->id}
                }
            }) {
                id
                name
                post {
                    id
                    title
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'post' => null,
                ],
            ],
        ]);
    }
}
