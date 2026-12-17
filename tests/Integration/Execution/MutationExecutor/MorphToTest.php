<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use GraphQL\Error\Error;
use GraphQL\Type\Definition\PhpEnumType;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Nuwave\Lighthouse\Execution\Arguments\ConnectTarget;
use Nuwave\Lighthouse\Execution\Arguments\PendingConnects;
use Nuwave\Lighthouse\Execution\TransactionalMutations;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Enums\ImageableType;
use Tests\Utils\Models\AlternateConnection;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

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

    public function testSkipsDeferredCheckWhenTargetMovedToAnotherConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updateImages(inputs: [UpdateImageInput!]!): [Image!]! @updateMany
        }

        type Image {
            id: ID!
        }

        input UpdateImageInput {
            id: ID!
            imageable: UpdateImageableOperations
        }

        input UpdateImageableOperations {
            connect: ConnectImageableInput
            delete: Boolean
        }

        input ConnectImageableInput {
            type: String!
            id: ID!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $alternateConnection = factory(AlternateConnection::class)->create();
        $this->assertInstanceOf(AlternateConnection::class, $alternateConnection);

        $connecting = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $connecting);

        $deleting = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $deleting);
        $deleting->imageable()->associate($alternateConnection);
        $deleting->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($connectingID: ID!, $deletingID: ID!, $taskID: ID!, $alternateConnectionID: ID!) {
            updateImages(inputs: [
                { id: $connectingID, imageable: { connect: { type: "Tests\\Utils\\Models\\Task", id: $taskID } } }
                { id: $connectingID, imageable: { connect: { type: "Tests\\Utils\\Models\\AlternateConnection", id: $alternateConnectionID } } }
                { id: $deletingID, imageable: { delete: true } }
            ]) {
                id
            }
        }
        GRAPHQL, [
            'connectingID' => $connecting->id,
            'deletingID' => $deleting->id,
            'taskID' => $task->id,
            'alternateConnectionID' => $alternateConnection->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame(0, AlternateConnection::count());
    }

    public function testChecksTargetOnTheChildConnectionWhenTheFirstRelationTargetedAnotherConnection(): void
    {
        $alternateConnection = factory(AlternateConnection::class)->create();
        $this->assertInstanceOf(AlternateConnection::class, $alternateConnection);

        $movingAway = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $movingAway);
        $movingAway->imageable()->associate($alternateConnection);
        $movingAway->save();

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $connectingMissing = factory(Image::class)->create();
        $this->assertInstanceOf(Image::class, $connectingMissing);

        $transactionalMutations = $this->app->make(TransactionalMutations::class);

        $this->expectExceptionObject(new Error('Cannot connect non-existing Task 999.'));
        $transactionalMutations->execute(
            mutation: static function () use ($movingAway, $task, $connectingMissing): void {
                $pendingConnects = Container::getInstance()->make(PendingConnects::class);

                /** @var \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model> $movingAwayImageable */
                $movingAwayImageable = $movingAway->imageable();
                $pendingConnects->connectMorphTo(
                    relation: $movingAwayImageable,
                    morphType: $task->getMorphClass(),
                    id: $task->id,
                );
                $movingAway->save();

                /** @var \Illuminate\Database\Eloquent\Relations\MorphTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model> $connectingMissingImageable */
                $connectingMissingImageable = $connectingMissing->imageable();
                $pendingConnects->connectMorphTo(
                    relation: $connectingMissingImageable,
                    morphType: $task->getMorphClass(),
                    id: 999,
                );
                $connectingMissing->save();
            },
            connectionName: null,
        );
    }

    public function testDefersCheckOfTargetWhenTheRelationWasBuiltForAnotherConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updateImages(inputs: [UpdateImageInput!]!): [Image!]! @updateMany
        }

        type Image {
            id: ID!
        }

        input UpdateImageInput {
            id: ID!
            imageable: UpdateImageableOperations
        }

        input UpdateImageableOperations {
            connect: ConnectImageableInput
            delete: Boolean
        }

        input ConnectImageableInput {
            type: String!
            id: ID!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $alternateConnection = factory(AlternateConnection::class)->create();
        $this->assertInstanceOf(AlternateConnection::class, $alternateConnection);

        $connecting = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $connecting);
        $connecting->imageable()->associate($alternateConnection);
        $connecting->save();

        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $deleting = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $deleting);
        $deleting->imageable()->associate($task);
        $deleting->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($connectingID: ID!, $deletingID: ID!, $taskID: ID!) {
            updateImages(inputs: [
                { id: $connectingID, imageable: { connect: { type: "Tests\\Utils\\Models\\Task", id: $taskID } } }
                { id: $deletingID, imageable: { delete: true } }
            ]) {
                id
            }
        }
        GRAPHQL, [
            'connectingID' => $connecting->id,
            'deletingID' => $deleting->id,
            'taskID' => $task->id,
        ])->assertGraphQLErrorMessage("Cannot connect non-existing Task {$task->id}.");

        $this->assertSame(1, Task::count());
    }

    public function testConnectsMorphTo(): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->name = 'first_task';
        $task->save();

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
                url
                imageable {
                    id
                    name
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'createImage' => [
                    'id' => '1',
                    'url' => 'foo',
                    'imageable' => [
                        'id' => '1',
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

    public function testConnectCreatedLaterInTheSameMutation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createActivities(inputs: [CreateActivityInput!]!): [Activity!]! @createMany
        }

        type Activity {
            id: ID!
            content: Post
        }

        type Post {
            id: ID!
        }

        input CreateActivityInput {
            content: ConnectContentMorphTo
            user: CreateUserBelongsTo
        }

        input ConnectContentMorphTo {
            connect: ConnectContentInput
        }

        input ConnectContentInput {
            type: String!
            id: ID!
        }

        input CreateUserBelongsTo {
            connect: ID
            create: CreateUserInput
        }

        input CreateUserInput {
            posts: CreatePostsHasMany
        }

        input CreatePostsHasMany {
            create: [CreatePostInput!]
        }

        input CreatePostInput {
            id: ID!
            title: String!
            task: CreateTaskBelongsTo
        }

        input CreateTaskBelongsTo {
            create: CreateTaskInput
        }

        input CreateTaskInput {
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($userID: ID!) {
            createActivities(inputs: [
                {
                    content: {
                        connect: {
                            type: "Tests\\Utils\\Models\\Post"
                            id: 1
                        }
                    }
                    user: { connect: $userID }
                }
                {
                    content: {
                        connect: {
                            type: "Tests\\Utils\\Models\\Post"
                            id: 1
                        }
                    }
                    user: {
                        create: {
                            posts: {
                                create: [{
                                    id: 1
                                    title: "foo"
                                    task: { create: { name: "bar" } }
                                }]
                            }
                        }
                    }
                }
            ]) {
                content {
                    id
                }
            }
        }
        GRAPHQL, [
            'userID' => $user->id,
        ])->assertExactJson([
            'data' => [
                'createActivities' => [
                    ['content' => ['id' => '1']],
                    ['content' => ['id' => '1']],
                ],
            ],
        ]);
    }

    public function testConnectCreatedLaterInTheSameMutationThroughRelationWithDefault(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createActivities(inputs: [CreateActivityInput!]!): [Activity!]! @createMany
        }

        type Activity {
            id: ID!
            contentWithDefault: Post
        }

        type Post {
            id: ID!
        }

        input CreateActivityInput {
            contentWithDefault: ConnectContentMorphTo
            user: CreateUserBelongsTo
        }

        input ConnectContentMorphTo {
            connect: ConnectContentInput
        }

        input ConnectContentInput {
            type: String!
            id: ID!
        }

        input CreateUserBelongsTo {
            connect: ID
            create: CreateUserInput
        }

        input CreateUserInput {
            posts: CreatePostsHasMany
        }

        input CreatePostsHasMany {
            create: [CreatePostInput!]
        }

        input CreatePostInput {
            id: ID!
            title: String!
            task: CreateTaskBelongsTo
        }

        input CreateTaskBelongsTo {
            create: CreateTaskInput
        }

        input CreateTaskInput {
            name: String!
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($userID: ID!) {
            createActivities(inputs: [
                {
                    contentWithDefault: {
                        connect: {
                            type: "Tests\\Utils\\Models\\Post"
                            id: 1
                        }
                    }
                    user: { connect: $userID }
                }
                {
                    contentWithDefault: {
                        connect: {
                            type: "Tests\\Utils\\Models\\Post"
                            id: 1
                        }
                    }
                    user: {
                        create: {
                            posts: {
                                create: [{
                                    id: 1
                                    title: "foo"
                                    task: { create: { name: "bar" } }
                                }]
                            }
                        }
                    }
                }
            ]) {
                contentWithDefault {
                    id
                }
            }
        }
        GRAPHQL, [
            'userID' => $user->id,
        ])->assertExactJson([
            'data' => [
                'createActivities' => [
                    ['contentWithDefault' => ['id' => '1']],
                    ['contentWithDefault' => ['id' => '1']],
                ],
            ],
        ]);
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
        ])->assertGraphQLErrorMessage(ConnectTarget::morphTypeIsNotModel($morphType));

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

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createImageWithEnumType(input: {
                url: "foo"
                imageable: {
                    connect: {
                        type: TASK
                        id: 1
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
                'createImageWithEnumType' => [
                    'id' => '1',
                    'url' => 'foo',
                    'imageable' => [
                        'id' => '1',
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

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertImage(input: {
                id: 1
                url: "foo"
                imageable: {
                    connect: {
                        type: "Tests\\Utils\\Models\\Task"
                        id: 1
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
                        'id' => '1',
                        'name' => 'first_task',
                    ],
                ],
            ],
        ]);
    }

    public function testAllowsNullOperations(): void
    {
        factory(Image::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            updateImage(input: {
                id: 1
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
                id: 1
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
                id: 1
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
