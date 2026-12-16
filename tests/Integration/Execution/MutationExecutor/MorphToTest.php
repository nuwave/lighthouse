<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use GraphQL\Type\Definition\PhpEnumType;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Nuwave\Lighthouse\Execution\Arguments\NestedMorphTo;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Enums\ImageableType;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Task;

final class MorphToTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Task {
        id: ID
        name: String
    }

    type Image {
        id: ID
        url: String
        imageable: Task
    }

    type Mutation {
        createImage(input: CreateImageInput! @spread): Image @create
        createImageWithEnumType(input: CreateImageWithEnumTypeInput! @spread): Image @create
        updateImage(input: UpdateImageInput! @spread): Image @update
        upsertImage(input: UpsertImageInput! @spread): Image @upsert
    }

    input CreateImageInput {
        from: String
        to: String
        url: String
        imageable: CreateImageableOperations
    }

    input CreateImageableOperations {
        connect: ConnectImageableInput
    }

    input ConnectImageableInput {
        type: String!
        id: ID!
    }

    input CreateImageWithEnumTypeInput {
        from: String
        to: String
        url: String
        imageable: CreateImageableOperationsWithEnumType
    }

    input CreateImageableOperationsWithEnumType {
        connect: ConnectImageableWithEnumTypeInput
    }

    input ConnectImageableWithEnumTypeInput {
        type: ImageableType!
        id: ID!
    }

    input UpdateImageInput {
        id: ID!
        from: String
        to: String
        url: String
        imageable: UpdateImageableOperations
    }

    input UpdateImageableOperations {
        connect: ConnectImageableInput
        disconnect: Boolean
        delete: Boolean
    }

    input UpsertImageInput {
        id: ID!
        from: String
        to: String
        url: String
        imageable: UpsertImageableOperations
    }

    input UpsertImageableOperations {
        connect: ConnectImageableInput
        disconnect: Boolean
        delete: Boolean
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    public function testConnectsMorphTo(): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createImage(input: {
                url: "foo"
                imageable: {
                    connect: {
                        type: "Tests\\\\Utils\\\\Models\\\\Task"
                        id: {$task->id}
                    }
                }
            }) {
                id
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $image = Image::query()->sole();

        $response->assertJson([
            'data' => [
                'createImage' => [
                    'id' => (string) $image->id,
                    'url' => 'foo',
                    'imageable' => [
                        'id' => (string) $task->id,
                        'name' => 'first_task',
                    ],
                ],
            ],
        ]);
    }

    public function testConnectNonExisting(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createImage(input: {
                url: "foo"
                imageable: {
                    connect: {
                        type: "Tests\\Utils\\Models\\Task"
                        id: 1
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorMessage('Cannot connect non-existing Task 1.');

        $this->assertSame(0, Image::count());
    }

    /** @return iterable<array{string}> */
    public static function nonModelMorphTypes(): iterable
    {
        yield 'class with constructor side effects' => [Application::class];
        yield 'non-model class' => [\stdClass::class];
        yield 'non-existing class' => ['Tests\\Utils\\Models\\DoesNotExist'];
    }

    /** @dataProvider nonModelMorphTypes */
    #[DataProvider('nonModelMorphTypes')]
    public function testConnectRejectsNonModelMorphTypeBeforeInstantiating(string $morphType): void
    {
        $container = Container::getInstance();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($type: String!) {
            createImage(input: {
                url: "foo"
                imageable: {
                    connect: {
                        type: $type
                        id: 1
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'type' => $morphType,
        ])->assertGraphQLErrorMessage(NestedMorphTo::morphTypeIsNotModel($morphType));

        $this->assertSame($container, Container::getInstance());
        $this->assertSame(0, Image::count());
    }

    public function testConnectsMorphToWithEnumType(): void
    {
        if (PHP_VERSION_ID < 80100) {
            $this->markTestSkipped('Requires native enums.');
        }

        $typeRegistry = $this->app->make(TypeRegistry::class);
        $phpEnumType = new PhpEnumType(ImageableType::class); // @phpstan-ignore-line native enums not supported in all versions
        $typeRegistry->register($phpEnumType);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

        $response = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            createImageWithEnumType(input: {
                url: "foo"
                imageable: {
                    connect: {
                        type: TASK
                        id: {$task->id}
                    }
                }
            }) {
                id
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $image = Image::query()->sole();

        $response->assertJson([
            'data' => [
                'createImageWithEnumType' => [
                    'id' => (string) $image->id,
                    'url' => 'foo',
                    'imageable' => [
                        'id' => (string) $task->id,
                        'name' => 'first_task',
                    ],
                ],
            ],
        ]);
    }

    public function testConnectsMorphToWithUpsert(): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            upsertImage(input: {
                id: 1
                url: "foo"
                imageable: {
                    connect: {
                        type: "Tests\\\\Utils\\\\Models\\\\Task"
                        id: {$task->id}
                    }
                }
            }) {
                id
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'upsertImage' => [
                    'id' => '1',
                    'url' => 'foo',
                    'imageable' => [
                        'id' => (string) $task->id,
                        'name' => 'first_task',
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        $image = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $image);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateImage(input: {
                id: {$image->id}
                url: "foo"
                imageable: {
                    connect: null
                    disconnect: null
                    delete: null
                }
            }) {
                url
                imageable {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'updateImage' => [
                    'url' => 'foo',
                    'imageable' => null,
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
    public function testDisconnectsMorphTo(string $action): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $image->imageable()->associate($task);
        $image->url = 'bar';
        $image->save();

        $field = "{$action}Image";
        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$field}(input: {
                id: {$image->id}
                url: "foo"
                imageable: {
                    disconnect: true
                }
            }) {
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                $field => [
                    'url' => 'foo',
                    'imageable' => null,
                ],
            ],
        ]);
    }

    /** @dataProvider existingModelMutations */
    #[DataProvider('existingModelMutations')]
    public function testDeletesMorphTo(string $action): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $image->imageable()->associate($task);
        $image->url = 'bar';
        $image->save();

        $field = "{$action}Image";
        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$field}(input: {
                id: {$image->id}
                url: "foo"
                imageable: {
                    delete: true
                }
            }) {
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                $field => [
                    'url' => 'foo',
                    'imageable' => null,
                ],
            ],
        ]);

        $this->assertSame(0, Task::count());
    }
}
