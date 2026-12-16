<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Task;

final class MorphManyTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID!
        name: String!
        images: [Image!]!
    }

    type Image {
        id: ID!
        url: String
    }

    type Mutation {
        createTask(input: CreateTaskInput! @spread): Task @create
        updateTask(input: UpdateTaskInput! @spread): Task @update
        upsertTask(input: UpsertTaskInput! @spread): Task @upsert
    }

    input CreateTaskInput {
        name: String!
        images: CreateImageRelation
    }

    input CreateImageRelation {
        create: [CreateImageInput!]
        upsert: [UpsertImageInput!]
        connect: [ID!]
    }

    input CreateImageInput {
        url: String
    }

    input UpdateTaskInput {
        id: ID
        name: String
        images: UpdateImageRelation
    }

    input UpdateImageRelation {
        create: [CreateImageInput!]
        update: [UpdateImageInput!]
        upsert: [UpsertImageInput!]
        delete: [ID!]
        connect: [ID!]
        disconnect: [ID!]
    }

    input UpdateImageInput {
        id: ID!
        url: String
    }

    input UpsertTaskInput {
        id: ID
        name: String
        images: UpsertImageRelation
    }

    input UpsertImageRelation {
        create: [CreateImageInput!]
        update: [UpdateImageInput!]
        upsert: [UpsertImageInput!]
        delete: [ID!]
        connect: [ID!]
        disconnect: [ID!]
    }

    input UpsertImageInput {
        id: ID
        url: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testCreateWithNewMorphMany(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                images: {
                    create: [{
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    url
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
                    'images' => [
                        [
                            'url' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithUpsertMorphMany(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                images: {
                    upsert: [{
                        id: 1
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    url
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
                    'images' => [
                        [
                            'url' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithConnectMorphMany(): void
    {
        $image1 = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image1);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            mutation ($input: CreateTaskInput!) {
                createTask(input: $input) {
                    id
                    name
                    images {
                        url
                    }
                }
            }
        GRAPHQL, [
            'input' => [
                'name' => 'foo',
                'images' => [
                    'connect' => [
                        $image1->id,
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                'createTask' => [
                    'name' => 'foo',
                    'images' => [
                        [
                            'url' => $image1->url,
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertMorphManyWithoutId(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                images: {
                    upsert: [{
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    id
                    url
                }
            }
        }
        GRAPHQL);

        $task = Task::query()->sole();
        $image = Image::query()->sole();

        $response->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'images' => [
                        [
                            'id' => $image->id,
                            'url' => 'foo',
                        ],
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
                images: {
                    create: null
                    update: null
                    upsert: null
                    delete: null
                }
            }) {
                name
                images {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateTask' => [
                    'name' => 'foo',
                    'images' => [],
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
    public function testUpdateWithNewMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                images: {
                    create: [{
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    url
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'images' => [
                        [
                            'url' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpdateMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);
        $task->images()->save($image);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                images: {
                    update: [{
                        id: {$image->id}
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    url
                }
            }
        }
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'images' => [
                        [
                            'url' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);
        $task->images()->save($image);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                images: {
                    upsert: [{
                        id: {$image->id}
                        url: "foo"
                    }]
                }
            }) {
                id
                name
                images {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'images' => [
                        [
                            'url' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndDeleteMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);
        $task->images()->save($image);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: {$task->id}
                name: "foo"
                images: {
                    delete: [{$image->id}]
                }
            }) {
                id
                name
                images {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => (string) $task->id,
                    'name' => 'foo',
                    'images' => [],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndConnectMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);

        $upperAction = ucfirst($action);
        $actionInput = "{$upperAction}TaskInput";

        $newTaskName = 'foo';

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation (\$input: {$actionInput}!) {
                {$action}Task(input: \$input) {
                    id
                    name
                    images {
                        url
                    }
                }
            }
            GRAPHQL, [
            'input' => [
                'id' => $task->id,
                'name' => $newTaskName,
                'images' => [
                    'connect' => [
                        $image->id,
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => "{$task->id}",
                    'name' => $newTaskName,
                    'images' => [
                        [
                            'url' => $image->url,
                        ],
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndDisconnectMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $task->images()->save($image);

        $upperAction = ucfirst($action);
        $actionInput = "{$upperAction}TaskInput";

        $newTaskName = 'foo';

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation (\$input: {$actionInput}!) {
                {$action}Task(input: \$input) {
                    id
                    name
                    images {
                        url
                    }
                }
            }
            GRAPHQL, [
            'input' => [
                'id' => $task->id,
                'name' => $newTaskName,
                'images' => [
                    'disconnect' => [
                        $image->id,
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => "{$task->id}",
                    'name' => $newTaskName,
                    'images' => [],
                ],
            ],
        ]);

        $this->assertNull($image->refresh()->imageable);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDisconnectModelEventsMorphMany(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $task->images()->save($image);

        $upperAction = ucfirst($action);
        $actionInput = "{$upperAction}TaskInput";

        $calledImageSaving = 0;
        Image::saving(static function () use (&$calledImageSaving): void {
            ++$calledImageSaving;
        });

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            mutation (\$input: {$actionInput}!) {
                {$action}Task(input: \$input) {
                    id
                    images {
                        url
                    }
                }
            }
            GRAPHQL, [
            'input' => [
                'id' => $task->id,
                'images' => [
                    'disconnect' => [
                        $image->id,
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => "{$task->id}",
                    'images' => [],
                ],
            ],
        ]);

        $this->assertSame(1, $calledImageSaving);
    }
}
