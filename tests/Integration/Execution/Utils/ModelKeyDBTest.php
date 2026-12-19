<?php declare(strict_types=1);

namespace Tests\Integration\Execution\Utils;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Nuwave\Lighthouse\Exceptions\ClientSafeModelNotFoundException;
use Nuwave\Lighthouse\Execution\Utils\ModelKey;
use Nuwave\Lighthouse\GlobalId\GlobalId;
use Tests\DBTestCase;
use Tests\Utils\Models\Color;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\StringKeyModel;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class ModelKeyDBTest extends DBTestCase
{
    public function testWhereKeyAndEqWithFindAndDeleteOnNonNumericIntegerKey(): void
    {
        $existing = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $existing);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Query {
            user(id: ID! @whereKey): User @find
            userByEq(id: ID! @eq): User @find
        }

        type Mutation {
            deleteUser(id: ID! @whereKey): User @delete
            deleteUsers(ids: [ID!]! @whereKey): [User!]! @delete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user(id: "non-existing") {
                id
            }
            userByEq(id: "non-existing") {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'user' => null,
                'userByEq' => null,
            ],
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            deleteUser(id: "non-existing") {
                id
            }
            deleteUsers(ids: ["non-existing", "also-bad"]) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'deleteUser' => null,
                'deleteUsers' => [],
            ],
        ]);

        // Existing record must remain untouched
        $this->assertNotNull(User::find($existing->id));
    }

    public function testMixedValidAndInvalidIntegerKeyListOnlyAffectsValidExistingRecords(): void
    {
        $existing = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $existing);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Query {
            users(ids: [ID!]! @whereKey): [User!]! @all
        }

        type Mutation {
            deleteUsers(ids: [ID!]! @whereKey): [User!]! @delete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            users(ids: ["{$existing->id}", "non-existing"]) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'users' => [
                    ['id' => "{$existing->id}"],
                ],
            ],
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            deleteUsers(ids: ["{$existing->id}", "non-existing"]) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'deleteUsers' => [
                    ['id' => "{$existing->id}"],
                ],
            ],
        ]);

        $this->assertNull(User::find($existing->id));
    }

    public function testFindOrFailPreservesLaravelMissingIdKeysAndSupportsEloquentCollections(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        // Bound Eloquent collection resolves its models properly
        $found = ModelKey::find(User::query(), new EloquentCollection([$user]));
        $this->assertCount(1, $found);
        $this->assertSame($user->id, $found->first()?->getKey());

        try {
            ModelKey::findOrFail(User::query(), [$user->id, (string) $user->id, 'bad']);
            $this->fail('Expected ModelNotFoundException.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(User::class, $exception->getModel());
            $this->assertSame([2 => 'bad'], $exception->getIds());
        }
    }

    public function testOptionalAuthorizationAndEqAgreeOnDecimalAndScientificIds(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);
        $this->be($user);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Query {
            user(id: ID! @eq): User
                @canFind(ability: "guestOnly", find: "id", findOrFail: false)
                @find
        }
        GRAPHQL;

        // "1.0" and "1e0" must NOT bypass authorization to resolve User 1
        foreach (["{$user->id}.0", "{$user->id}e0", 'non-existing'] as $invalidId) {
            $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            {
                user(id: "{$invalidId}") {
                    id
                }
            }
            GRAPHQL)->assertExactJson([
                'data' => [
                    'user' => null,
                ],
            ]);
        }
    }

    public function testCanAndCanFindWithNonNumericIntegerKey(): void
    {
        $this->be(factory(User::class)->create());

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Query {
            canFindFail(id: ID! @whereKey): User
                @canFind(ability: "view", find: "id")
                @find
            canFindOptional(id: ID! @whereKey): User
                @canFind(ability: "view", find: "id", findOrFail: false)
                @find
            canLegacyFail(id: ID! @whereKey): User
                @can(ability: "view", find: "id")
                @find
            canFindListFail(ids: [ID!]! @whereKey): [User!]!
                @canFind(ability: "view", find: "ids")
                @all
            canFindListOptional(ids: [ID!]! @whereKey): [User!]!
                @canFind(ability: "view", find: "ids", findOrFail: false)
                @all
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            canFindFail(id: "non-existing") {
                id
            }
        }
        GRAPHQL)->assertGraphQLError(ClientSafeModelNotFoundException::fromLaravel(
            (new ModelNotFoundException())->setModel(User::class, 'non-existing'),
        ));

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            canLegacyFail(id: "non-existing") {
                id
            }
        }
        GRAPHQL)->assertGraphQLError(ClientSafeModelNotFoundException::fromLaravel(
            (new ModelNotFoundException())->setModel(User::class, 'non-existing'),
        ));

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            canFindListFail(ids: ["non-existing"]) {
                id
            }
        }
        GRAPHQL)->assertGraphQLError(ClientSafeModelNotFoundException::fromLaravel(
            (new ModelNotFoundException())->setModel(User::class, ['non-existing']),
        ));

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            canFindOptional(id: "non-existing") {
                id
            }
            canFindListOptional(ids: ["non-existing"]) {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'canFindOptional' => null,
                'canFindListOptional' => [],
            ],
        ]);
    }

    public function testUpdateWithNonNumericIntegerKeyThrowsModelNotFoundWithoutQueryingDatabase(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            name: String
        }

        type Mutation {
            updateUser(id: ID!, name: String): User @update
        }
        GRAPHQL;

        $caught = null;
        $this->assertQueryCountMatches(0, function () use (&$caught): void {
            try {
                $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
                mutation {
                    updateUser(id: "non-existing", name: "new") {
                        name
                    }
                }
                GRAPHQL);
            } catch (ModelNotFoundException $exception) {
                $caught = $exception;
            }
        });

        $this->assertInstanceOf(ModelNotFoundException::class, $caught);
        $this->assertSame(User::class, $caught->getModel());
        $this->assertSame(['non-existing'], $caught->getIds());
    }

    public function testNodeWithNonNumericIntegerKeyReturnsNullWithoutQueryingDatabase(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type User @node {
            name: String
        }
        GRAPHQL;

        $globalId = $this->app->make(GlobalId::class)->encode('User', 'non-existing');

        $this->assertQueryCountMatches(0, function () use ($globalId): void {
            $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            {
                node(id: "{$globalId}") {
                    id
                }
            }
            GRAPHQL)->assertExactJson([
                'data' => [
                    'node' => null,
                ],
            ]);
        });
    }

    public function testNestedBelongsToConnectAndManyToManyDisconnectDeleteWithNonNumericKeys(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $role = factory(Role::class)->create();
        $this->assertInstanceOf(Role::class, $role);
        $user->roles()->attach($role->id);

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
        }

        type User {
            id: ID!
            roles: [Role!]! @belongsToMany
        }

        type Role {
            id: ID!
        }

        input CreateTaskInput {
            name: String!
            user: ConnectUserBelongsTo
        }

        input ConnectUserBelongsTo {
            connect: ID
        }

        input UpdateUserInput {
            id: ID!
            roles: UpdateRolesBelongsToMany
        }

        input UpdateRolesBelongsToMany {
            disconnect: [ID!]
            delete: [ID!]
        }

        type Mutation {
            createTask(input: CreateTaskInput! @spread): Task @create
            updateUser(input: UpdateUserInput! @spread): User @update
        }
        GRAPHQL;

        $this->assertQueryCountMatches(0, function (): void {
            $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            mutation {
                createTask(input: {
                    name: "Test"
                    user: {
                        connect: "non-existing"
                    }
                }) {
                    id
                }
            }
            GRAPHQL)->assertGraphQLErrorMessage('Cannot connect non-existing User non-existing.');
        });

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            updateUser(input: {
                id: "{$user->id}"
                roles: {
                    disconnect: ["non-existing"]
                    delete: ["non-existing"]
                }
            }) {
                id
                roles {
                    id
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'updateUser' => [
                    'id' => "{$user->id}",
                    'roles' => [
                        ['id' => "{$role->id}"],
                    ],
                ],
            ],
        ]);
    }

    public function testSoftDeletesForceDeleteAndRestoreWithNonNumericIntegerKey(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
        }

        type Mutation {
            forceDeleteTask(id: ID! @whereKey): Task @forceDelete
            restoreTask(id: ID! @whereKey): Task @restore
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            forceDeleteTask(id: "non-existing") {
                id
            }
            restoreTask(id: "non-existing") {
                id
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'forceDeleteTask' => null,
                'restoreTask' => null,
            ],
        ]);

        $this->assertNotNull(Task::find($task->id));
    }

    public function testStringKeyModelStillLooksUpNonNumericIds(): void
    {
        $color = factory(Color::class)->create();
        $this->assertInstanceOf(Color::class, $color);

        $item = new StringKeyModel();
        $item->barcode = 'non-numeric-key';
        $item->uuid = 'uuid-123';
        $item->name = 'Widget';
        $item->color()->associate($color);
        $item->save();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type StringKeyModel @model(class: "Tests\\Utils\\Models\\StringKeyModel") {
            barcode: ID!
            name: String!
        }

        type Query {
            item(barcode: ID! @whereKey): StringKeyModel @find
            itemByEq(barcode: ID! @eq): StringKeyModel @find
        }

        type Mutation {
            deleteItem(barcode: ID! @whereKey): StringKeyModel @delete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            item(barcode: "non-numeric-key") {
                barcode
                name
            }
            itemByEq(barcode: "non-numeric-key") {
                barcode
                name
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'item' => [
                    'barcode' => 'non-numeric-key',
                    'name' => 'Widget',
                ],
                'itemByEq' => [
                    'barcode' => 'non-numeric-key',
                    'name' => 'Widget',
                ],
            ],
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            deleteItem(barcode: "non-numeric-key") {
                barcode
                name
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'deleteItem' => [
                    'barcode' => 'non-numeric-key',
                    'name' => 'Widget',
                ],
            ],
        ]);

        $this->assertNull(StringKeyModel::find('non-numeric-key'));
    }
}
