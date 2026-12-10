<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use GraphQL\Error\Error;
use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\Execution\Arguments\PendingConnects;
use Nuwave\Lighthouse\Execution\TransactionalMutations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\AlternateConnection;
use Tests\Utils\Models\Color;
use Tests\Utils\Models\Comment;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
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

    private const CONNECT_CREATED_LATER_SCHEMA = /** @lang GraphQL */ <<<'GRAPHQL'
    type Mutation {
        createTask(input: CreateTaskInput! @spread): Task @create
    }

    type Task {
        id: ID!
        user: User @belongsTo
    }

    type User {
        id: ID!
    }

    input CreateTaskInput {
        name: String!
        user: ConnectUserBelongsTo
        post: CreatePostHasOne
    }

    input ConnectUserBelongsTo {
        connect: ID
    }

    input CreatePostHasOne {
        create: CreatePostInput
    }

    input CreatePostInput {
        title: String!
        user: CreateUserBelongsTo
    }

    input CreateUserBelongsTo {
        create: CreateUserInput
    }

    input CreateUserInput {
        id: ID!
    }
    GRAPHQL;

    private const CONNECT_CREATED_LATER_MUTATION = /** @lang GraphQL */ <<<'GRAPHQL'
    mutation {
        createTask(input: {
            name: "foo"
            user: { connect: 1 }
            post: {
                create: {
                    title: "bar"
                    user: { create: { id: 1 } }
                }
            }
        }) {
            user {
                id
            }
        }
    }
    GRAPHQL;

    public function testCreateAndConnectWithBelongsTo(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    connect: 1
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
                'createTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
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

    public function testConnectNonExistingFromChildHiddenByGlobalScope(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($name: String!) {
            createTask(input: {
                name: $name
                user: {
                    connect: 1
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'name' => Task::CLEANING,
        ])->assertGraphQLErrorMessage('Cannot connect non-existing User 1.');

        $this->assertSame(0, Task::withoutGlobalScopes()->count());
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

    public function testConnectByKeyTheDatabaseConsidersEqual(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createTask(input: CreateTaskInput! @spread): Task @create
        }

        type Task {
            id: ID!
        }

        input CreateTaskInput {
            userByName: ConnectUserBelongsTo
        }

        input ConnectUserBelongsTo {
            connect: ID
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->make();
        $this->assertInstanceOf(User::class, $user);
        $user->name = 'Sepp';
        $user->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                userByName: { connect: "sepp" }
            }) {
                id
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->assertSame(1, Task::count());
    }

    public function testConnectFromChildWithCompositeKey(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createProduct(input: CreateProductInput! @spread): Product @create
        }

        type Product {
            barcode: String!
        }

        input CreateProductInput {
            barcode: String!
            uuid: String!
            name: String!
            color: ConnectColorBelongsTo
        }

        input ConnectColorBelongsTo {
            connect: ID
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $color = factory(Color::class)->create();
        $this->assertInstanceOf(Color::class, $color);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($colorID: ID!) {
            createProduct(input: {
                barcode: "foo"
                uuid: "bar"
                name: "baz"
                color: { connect: $colorID }
            }) {
                barcode
            }
        }
        GRAPHQL, [
            'colorID' => $color->id,
        ])->assertExactJson([
            'data' => [
                'createProduct' => [
                    'barcode' => 'foo',
                ],
            ],
        ]);
    }

    public function testForgetsConnectsOfFailedNestedMutation(): void
    {
        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->user_id = 1;
        $task->save();

        $transactionalMutations = $this->app->make(TransactionalMutations::class);
        $transactionalMutations->execute(
            mutation: static function () use ($transactionalMutations, $task): void {
                try {
                    $transactionalMutations->execute(
                        mutation: static function () use ($task): never {
                            /** @var \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model> $user */
                            $user = $task->user();
                            Container::getInstance()
                                ->make(PendingConnects::class)
                                ->connect(
                                    relation: $user,
                                    related: $user->getRelated(),
                                    qualifiedKey: $user->getQualifiedOwnerKeyName(),
                                    id: 2,
                                );
                            $user->associate(2);
                            $task->save();

                            throw new \RuntimeException('Nested mutation failed.');
                        },
                        connectionName: null,
                    );
                } catch (\RuntimeException) {
                }
            },
            connectionName: null,
        );

        $task->refresh();
        $this->assertSame(1, $task->user_id);
    }

    public function testKeepsConnectsOfFailedNestedMutationOnAnotherConnection(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $transactionalMutations = $this->app->make(TransactionalMutations::class);

        $this->expectExceptionObject(new Error('Cannot connect non-existing User 2.'));
        $transactionalMutations->execute(
            mutation: static function () use ($transactionalMutations, $task): void {
                try {
                    $transactionalMutations->execute(
                        mutation: static function () use ($task): never {
                            /** @var \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model> $user */
                            $user = $task->user();
                            Container::getInstance()
                                ->make(PendingConnects::class)
                                ->connect(
                                    relation: $user,
                                    related: $user->getRelated(),
                                    qualifiedKey: $user->getQualifiedOwnerKeyName(),
                                    id: 2,
                                );
                            $user->associate(2);
                            $task->save();

                            throw new \RuntimeException('Nested mutation failed.');
                        },
                        connectionName: DBTestCase::ALTERNATE_CONNECTION,
                    );
                } catch (\RuntimeException) {
                }
            },
            connectionName: null,
        );
    }

    public function testConnectFromChildWhoseDeletionRolledBack(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $transactionalMutations = $this->app->make(TransactionalMutations::class);

        $this->expectExceptionObject(new Error('Cannot connect non-existing User 2.'));
        $transactionalMutations->execute(
            mutation: static function () use ($transactionalMutations, $task): void {
                /** @var \Illuminate\Database\Eloquent\Relations\BelongsTo<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model> $user */
                $user = $task->user();
                Container::getInstance()
                    ->make(PendingConnects::class)
                    ->connect(
                        relation: $user,
                        related: $user->getRelated(),
                        qualifiedKey: $user->getQualifiedOwnerKeyName(),
                        id: 2,
                    );
                $user->associate(2);
                $task->save();

                try {
                    $transactionalMutations->execute(
                        mutation: static function () use ($task): never {
                            $task->forceDelete();

                            throw new \RuntimeException('Nested mutation failed.');
                        },
                        connectionName: null,
                    );
                } catch (\RuntimeException) {
                }
            },
            connectionName: null,
        );
    }

    public function testConnectChecksRightAwayForRelatedOnAnotherConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updateAlternateConnections(inputs: [UpdateAlternateConnectionInput!]!): [AlternateConnection!]! @updateMany
        }

        type AlternateConnection {
            id: ID!
        }

        input UpdateAlternateConnectionInput {
            id: ID!
            user: UpdateUserBelongsTo
        }

        input UpdateUserBelongsTo {
            connect: ID
            delete: Boolean
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $connecting = factory(AlternateConnection::class)->create();
        $this->assertInstanceOf(AlternateConnection::class, $connecting);

        $deleting = factory(AlternateConnection::class)->make();
        $this->assertInstanceOf(AlternateConnection::class, $deleting);
        $deleting->user()->associate($user);
        $deleting->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($connectingID: ID!, $deletingID: ID!, $userID: ID!) {
            updateAlternateConnections(inputs: [
                { id: $connectingID, user: { connect: $userID } }
                { id: $deletingID, user: { delete: true } }
            ]) {
                id
            }
        }
        GRAPHQL, [
            'connectingID' => $connecting->id,
            'deletingID' => $deleting->id,
            'userID' => $user->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame(0, User::count());
    }

    public function testConnectChecksRightAwayForChildOnAnotherConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updatePosts(inputs: [UpdatePostInput!]!): [Post!]! @updateMany
        }

        type Post {
            id: ID!
        }

        input UpdatePostInput {
            id: ID!
            alternateConnections: CreateAlternateConnectionsHasMany
            user: DeleteUserBelongsTo
        }

        input CreateAlternateConnectionsHasMany {
            create: [CreateAlternateConnectionInput!]
        }

        input CreateAlternateConnectionInput {
            user: ConnectUserBelongsTo
        }

        input ConnectUserBelongsTo {
            connect: ID
        }

        input DeleteUserBelongsTo {
            delete: Boolean
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $connecting = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $connecting);

        $deleting = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $deleting);
        $deleting->user()->associate($user);
        $deleting->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($connectingID: ID!, $deletingID: ID!, $userID: ID!) {
            updatePosts(inputs: [
                { id: $connectingID, alternateConnections: { create: [{ user: { connect: $userID } }] } }
                { id: $deletingID, user: { delete: true } }
            ]) {
                id
            }
        }
        GRAPHQL, [
            'connectingID' => $connecting->id,
            'deletingID' => $deleting->id,
            'userID' => $user->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame(0, User::whereKey($user->id)->count());
        $this->assertSame(1, AlternateConnection::count());
    }

    public function testConnectCreatedLaterInTheSameMutation(): void
    {
        $this->schema = self::CONNECT_CREATED_LATER_SCHEMA . self::PLACEHOLDER_QUERY;

        $this->graphQL(self::CONNECT_CREATED_LATER_MUTATION)->assertExactJson([
            'data' => [
                'createTask' => [
                    'user' => [
                        'id' => '1',
                    ],
                ],
            ],
        ]);
    }

    public function testConnectAndDisconnectNonExisting(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createTask(input: CreateTaskInput! @spread): Task @create
        }

        type Task {
            id: ID!
            user: User @belongsTo
        }

        type User {
            id: ID!
        }

        input CreateTaskInput {
            name: String!
            user: ConnectUserBelongsTo
        }

        input ConnectUserBelongsTo {
            connect: ID
            disconnect: Boolean
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: { connect: 1, disconnect: true }
            }) {
                user {
                    id
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'createTask' => [
                    'user' => null,
                ],
            ],
        ]);
    }

    public function testConnectDeletedLaterInTheSameMutation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            createPost(input: CreatePostInput! @spread): Post @create
        }

        type Post {
            id: ID!
        }

        input CreatePostInput {
            title: String!
            task: ConnectTaskBelongsTo
            user: UpdateUserBelongsTo
        }

        input ConnectTaskBelongsTo {
            connect: ID
        }

        input UpdateUserBelongsTo {
            update: UpdateUserInput
        }

        input UpdateUserInput {
            id: ID!
            tasks: DeleteTasksHasMany
        }

        input DeleteTasksHasMany {
            delete: [ID!]
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $task);
        $task->user()->associate($user);
        $task->save();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($taskID: ID!, $userID: ID!) {
            createPost(input: {
                title: "foo"
                task: { connect: $taskID }
                user: {
                    update: {
                        id: $userID
                        tasks: { delete: [$taskID] }
                    }
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'taskID' => $task->id,
            'userID' => $user->id,
        ])->assertGraphQLErrorMessage("Cannot connect non-existing Task {$task->id}.");

        $this->assertSame(0, Post::count());
        $this->assertSame(1, Task::count());
    }

    public function testConnectFromChildSoftDeletedLaterInTheSameMutation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updateUser(input: UpdateUserInput! @spread): User @update
        }

        type User {
            id: ID!
        }

        input UpdateUserInput {
            id: ID!
            posts: CreateAndDeletePostsHasMany
        }

        input CreateAndDeletePostsHasMany {
            create: [CreatePostInput!]
            delete: [ID!]
        }

        input CreatePostInput {
            id: ID!
            title: String!
            task: ConnectTaskBelongsTo
        }

        input ConnectTaskBelongsTo {
            connect: ID
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($userID: ID!) {
            updateUser(input: {
                id: $userID
                posts: {
                    create: [{ id: 1, title: "foo", task: { connect: 1 } }]
                    delete: [1]
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'userID' => $user->id,
        ])->assertGraphQLErrorMessage('Cannot connect non-existing Task 1.');

        $this->assertSame(0, Post::withTrashed()->count());
    }

    public function testConnectFromChildPermanentlyDeletedLaterInTheSameMutation(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Mutation {
            updatePost(input: UpdatePostInput! @spread): Post @update
        }

        type Post {
            id: ID!
        }

        input UpdatePostInput {
            id: ID!
            comments: CreateAndDeleteCommentsHasMany
        }

        input CreateAndDeleteCommentsHasMany {
            create: [CreateCommentInput!]
            delete: [ID!]
        }

        input CreateCommentInput {
            id: ID!
            comment: String!
            user: ConnectUserBelongsTo
        }

        input ConnectUserBelongsTo {
            connect: ID
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($postID: ID!) {
            updatePost(input: {
                id: $postID
                comments: {
                    create: [{ id: 1, comment: "foo", user: { connect: 999 } }]
                    delete: [1]
                }
            }) {
                id
            }
        }
        GRAPHQL, [
            'postID' => $post->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame(0, Comment::count());
    }

    public function testConnectCreatedLaterWithoutTransactionalMutations(): void
    {
        config(['lighthouse.transactional_mutations' => false]);
        $this->schema = self::CONNECT_CREATED_LATER_SCHEMA . self::PLACEHOLDER_QUERY;

        $this->graphQL(self::CONNECT_CREATED_LATER_MUTATION)
            ->assertGraphQLErrorMessage('Cannot connect non-existing User 1.');
    }

    public function testBelongsToExplicitNullHasNoEffect(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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
        GRAPHQL)->assertJson([
            'data' => [
                'createTask' => [
                    'id' => '1',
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

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
                name: "foo"
                user: {
                    connect: 1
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
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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
        GRAPHQL)->assertJson([
            'data' => [
                'createTask' => [
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
                    ],
                ],
            ],
        ]);
    }

    public function testUpsertWithNewBelongsTo(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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
        GRAPHQL)->assertJson([
            'data' => [
                'createTask' => [
                    'id' => '1',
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
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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

    public function testUpsertBelongsToWithIDNull(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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

    public function testUpsertUsingCreateWithNewBelongsTo(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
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

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createTask(input: {
                name: "foo"
                user: {
                    update: {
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
                'createTask' => [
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

    public function testUpsertUsingCreateAndUpdateBelongsTo(): void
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
                    update: {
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
        $user->company()->dissociate();
        $user->team()->dissociate();
        $user->save();

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            updateUser(input: {
                id: 1
                name: "user"
                company: {
                    update: {
                        id: 1
                        name: "company"
                    }
                }
                team: {
                    update: {
                        id: 1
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
                    'id' => '1',
                    'name' => 'user',
                    'company' => [
                        'id' => '1',
                        'name' => 'company',
                    ],
                    'team' => [
                        'id' => '1',
                        'name' => 'team',
                    ],
                ],
            ],
        ]);

        $updateUsersQueries = array_filter($queries, static fn (string $sql): bool => str_starts_with($sql, 'update `users`'));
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

        $task->user()->create();

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            {$action}Task(input: {
                id: 1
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
                    'id' => '1',
                    'name' => 'foo',
                    'user' => null,
                ],
            ],
        ]);

        $this->assertNotNull(
            User::find(1),
            'Must not delete the second model.',
        );

        $task = Task::query()->findOrFail(1);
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

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertTask(input: {
                id: 1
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
                    'id' => '1',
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
        GRAPHQL,
        )->assertJson([
            'data' => [
                "{$action}Task" => [
                    'id' => '1',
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
            User::find(1),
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
                id: 1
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
                    'id' => '1',
                    'name' => 'foo',
                    'user' => [
                        'id' => '1',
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
                    'id' => '1',
                    'name' => 'foo',
                    'roles' => [
                        [
                            'id' => '1',
                            'name' => 'bar',
                        ],
                    ],
                ],
            ],
        ]);

        // The first User has the first Role.
        $role = Role::query()->firstOrFail();
        $this->assertSame([1], $role->users()->pluck('users.id')->toArray());

        // Create another User.
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            upsertUser(input: {
                id: "1"
                name: "fooz"
                rolesPivot: {
                    upsert: [{
                        id: "1"
                        role: {
                            upsert: {
                                id: "1"
                                name: "baz"
                                users: {
                                    sync: ["2"] # Here the first User is switching the relationship of the first Role to another User.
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
                    'id' => '1',
                    'name' => 'fooz',
                    'roles' => [],
                ],
            ],
        ]);

        $this->assertSame([2], $role->users()->pluck('users.id')->toArray());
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
        $this->graphQL($query)->assertJson([
            'data' => [
                'createRoleUser' => [
                    'id' => '1',
                    'meta' => 'asdf',
                    'user' => [
                        'id' => '1',
                        'name' => 'some username',
                    ],
                    'role' => [
                        'id' => '1',
                        'name' => 'some rolename',
                    ],
                ],
            ],
        ]);

        // We should be able to repeat this query and create new entries the same way
        $this->graphQL($query)->assertJson([
            'data' => [
                'createRoleUser' => [
                    'id' => '2',
                    'meta' => 'asdf',
                    'user' => [
                        'id' => '2',
                        'name' => 'some username',
                    ],
                    'role' => [
                        'id' => '2',
                        'name' => 'some rolename',
                    ],
                ],
            ],
        ]);
    }
}
