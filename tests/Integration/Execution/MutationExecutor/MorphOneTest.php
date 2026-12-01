<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Task;

final class MorphOneTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID!
        name: String!
        image: Image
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
        image: CreateImageRelation
    }

    input CreateImageRelation {
        create: CreateImageInput
        upsert: UpsertImageInput
    }

    input CreateImageInput {
        url: String
    }

    input UpdateTaskInput {
        id: ID!
        name: String
        image: UpdateImageRelation
    }

    input UpdateImageRelation {
        create: CreateImageInput
        update: UpdateImageInput
        upsert: UpsertImageInput
        delete: ID
    }

    input UpdateImageInput {
        id: ID!
        url: String
    }

    input UpsertTaskInput {
        id: ID
        name: String
        image: UpsertImageRelation
    }

    input UpsertImageRelation {
        create: CreateImageInput
        update: UpdateImageInput
        upsert: UpsertImageInput
        delete: ID
    }

    input UpsertImageInput {
        id: ID
        url: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testCreateWithNewMorphOne(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                image: {
                    create: {
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'createTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    public function testCreateWithUpsertMorphOne(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                image: {
                    upsert: {
                        id: 1
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'createTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertMorphOneWithoutId(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                name: "foo"
                image: {
                    upsert: {
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    id
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'id' => 1,
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        factory(Task::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            updateTask(input: {
                id: 1
                name: "foo"
                image: {
                    create: null
                    update: null
                    upsert: null
                    delete: null
                }
            }) {
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateTask' => [
                    'name' => 'foo',
                    'image' => null,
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
    public function testUpdateWithNewMorphOne(string $action): void
    {
        factory(Task::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    create: {
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateWithUpsertMorphOne(string $action): void
    {
        factory(Task::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    upsert: {
                        id: 1
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingMorphOneWithNewID(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $task->image()->save($image);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    upsert: {
                        id: 2
                        url: "foo"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot upsert a related model: the Image of this Task has a different ID than 2. To modify the Image, omit the ID or use its own. To replace it, delete it in a separate mutation first, then create the new one.');

        $this->assertSame(1, Image::count());
        $this->assertNotSame('foo', $image->refresh()->url);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpsertExistingMorphOneWithIDOfOtherParentsChild(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);
        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $task->image()->save($image);

        $otherTask = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $otherTask);
        $otherTasksImage = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $otherTasksImage);
        $otherTask->image()->save($otherTasksImage);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    upsert: {
                        id: 2
                        url: "foo"
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot upsert a related model: the Image of this Task has a different ID than 2. To modify the Image, omit the ID or use its own. To replace it, delete it in a separate mutation first, then create the new one.');

        $otherTasksImage->refresh();
        $this->assertSame($otherTask->id, $otherTasksImage->imageable_id);
        $this->assertNotSame('foo', $otherTasksImage->url);
        $this->assertNotSame('foo', $image->refresh()->url);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndUpdateMorphOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $task->images()
            ->save(
                factory(Image::class)->create(),
            );

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    update: {
                        id: 1
                        url: "foo"
                    }
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testUpdateAndDeleteMorphOne(string $action): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $task->images()
            ->save(
                factory(Image::class)->create(),
            );

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
                name: "foo"
                image: {
                    delete: 1
                }
            }) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => null,
                ],
            ],
        ]);
    }

    public function testNestedConnectMorphOne(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($input: UpdateTaskInput!) {
            updateTask(input: $input) {
                id
                name
                image {
                    url
                }
            }
        }
        GRAPHQL, [
            'input' => [
                'id' => $task->id,
                'name' => 'foo',
                'image' => [
                    'upsert' => [
                        'id' => $image->id,
                        'url' => 'foo',
                    ],
                ],
            ],
        ])->assertJson([
            'data' => [
                'updateTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'image' => [
                        'url' => 'foo',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertMorphOneWithoutRelationFailsWhenScopedToParent(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $task = factory(Task::class)->create();
        $otherTask = factory(Task::class)->create();
        $otherTasksImage = factory(Image::class)->make();
        $otherTasksImage->url = 'original';
        $otherTasksImage->imageable()->associate($otherTask);
        $otherTasksImage->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($taskID: ID!, $imageID: ID!) {
            updateTask(input: {
                id: $taskID
                image: {
                    upsert: { id: $imageID, url: "hacked" }
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'taskID' => $task->id,
            'imageID' => $otherTasksImage->id,
        ])->assertGraphQLErrorMessage("Cannot modify a model that is not related to the given parent: {$otherTasksImage->id}.");

        $otherTasksImage->refresh();
        $this->assertSame('original', $otherTasksImage->url);
        $this->assertSame($otherTask->id, $otherTasksImage->imageable_id);
    }
}
