<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\Tag;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class ParentRelationScopeTest extends DBTestCase
{
    private const UNRELATED_ID = 42;

    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type Mutation {
        updateUser(input: UpdateUserInput! @spread): User @update
        updateTask(input: UpdateTaskInput! @spread): Task @update
        updateRole(input: UpdateRoleInput! @spread): Role @update
    }

    type User {
        id: ID!
    }

    type Task {
        id: ID!
    }

    type Role {
        id: ID!
    }

    input UpdateUserInput {
        id: ID!
        tasks: ManyTasks
        taskNames: ManyTasks
        tasksOrUnassigned: ManyTasks
        roles: ManyRoles
    }

    input UpdateTaskInput {
        id: ID!
        post: OnePost
        image: OneImage
        images: ManyImages
        tags: ManyTags
    }

    input UpdateRoleInput {
        id: ID!
        usersByCompany: ManyUsers
    }

    input ManyTasks {
        delete: [ID!]
        disconnect: [ID!]
        update: [NamedInput!]
        upsert: [NamedInput!]
    }

    input ManyRoles {
        delete: [ID!]
        disconnect: [ID!]
        update: [NamedInput!]
        upsert: [NamedInput!]
    }

    input ManyTags {
        delete: [ID!]
        disconnect: [ID!]
        update: [NamedInput!]
        upsert: [NamedInput!]
    }

    input ManyImages {
        delete: [ID!]
        disconnect: [ID!]
        update: [ImageInput!]
        upsert: [ImageInput!]
    }

    input ManyUsers {
        disconnect: [ID!]
    }

    input OnePost {
        delete: ID
        update: PostInput
        upsert: PostInput
    }

    input OneImage {
        delete: ID
        update: ImageInput
        upsert: ImageInput
    }

    input NamedInput {
        id: ID!
        name: String
    }

    input ImageInput {
        id: ID!
        url: String
    }

    input PostInput {
        id: ID!
        title: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lighthouse.nested_mutations_scope_to_parent' => true]);
    }

    /** @return iterable<array{string, string}> */
    public static function operations(): iterable
    {
        foreach (['tasks', 'images', 'roles', 'tags'] as $relation) {
            foreach (['delete', 'disconnect', 'update', 'upsert'] as $operation) {
                yield "{$relation} {$operation}" => [$relation, $operation];
            }
        }

        foreach (['post', 'image'] as $relation) {
            foreach (['delete', 'update', 'upsert'] as $operation) {
                yield "{$relation} {$operation}" => [$relation, $operation];
            }
        }
    }

    #[DataProvider('operations')]
    public function testModifiesRelatedModel(string $relationName, string $operation): void
    {
        $family = $this->family($relationName);
        $related = $family['related'];

        $this
            ->updateParent($family, $operation, $related->getKey())
            ->assertGraphQLErrorFree();

        $this->assertOutcome($family, $operation, $related);
    }

    #[DataProvider('operations')]
    public function testRejectsUnrelatedModel(string $relationName, string $operation): void
    {
        $family = $this->family($relationName);
        $unrelated = $family['unrelated'];

        if ($operation === 'upsert' && in_array($relationName, ['post', 'image'], true)) {
            // With a related model, the upsert fails before the scope check, see HasOneTest
            $family['related']->delete();
        }

        $this
            ->updateParent($family, $operation, $unrelated->getKey())
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: 42.');

        $this->assertNotNull($unrelated::query()->find(self::UNRELATED_ID));
        $this->assertNotSame('changed', $unrelated::query()->findOrFail(self::UNRELATED_ID)->getAttribute($family['field']));
    }

    /** @return iterable<array{string}> */
    public static function operationsOnHasMany(): iterable
    {
        yield ['delete'];
        yield ['disconnect'];
        yield ['update'];
        yield ['upsert'];
    }

    #[DataProvider('operationsOnHasMany')]
    public function testOptionOffAllowsUnrelatedModel(string $operation): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => false]);

        $family = $this->family('tasks');
        $unrelated = $family['unrelated'];

        $this
            ->updateParent($family, $operation, $unrelated->getKey())
            ->assertGraphQLErrorFree();

        $this->assertOutcome($family, $operation, $unrelated);
    }

    public function testOptionOffAllowsDetachingUnrelatedBelongsToMany(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => false]);

        $family = $this->family('roles');
        $unrelated = $family['unrelated'];

        $this
            ->updateParent($family, 'delete', $unrelated->getKey())
            ->assertGraphQLErrorFree();

        $this->assertNull(Role::find($unrelated->getKey()));
    }

    public function testUpsertWithIdExistingNowhereCreates(): void
    {
        $user = factory(User::class)->create();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!) {
            updateUser(input: {
                id: $id
                tasks: { upsert: [{ id: 999, name: "created" }] }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame($user->id, Task::findOrFail(999)->user_id);
    }

    public function testUpsertWithSoftDeletedIdOfOtherParentFails(): void
    {
        $family = $this->family('tasks');
        $unrelated = $family['unrelated'];
        $this->assertInstanceOf(Task::class, $unrelated);
        $unrelated->delete();

        $this
            ->updateParent($family, 'upsert', $unrelated->getKey())
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: 42.');

        $this->assertSame(
            $family['otherParent']->getKey(),
            Task::withTrashed()->findOrFail(self::UNRELATED_ID)->user_id,
        );
    }

    public function testChecksAllIdsBeforeChangingAnything(): void
    {
        $family = $this->family('tasks');
        $related = $family['related'];

        $this
            ->updateParent($family, 'delete', [$related->getKey(), self::UNRELATED_ID, 43])
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: 42, 43.');

        $this->assertNotNull(Task::find($related->getKey()));
    }

    public function testRelationWithUnbracketedOrWhere(): void
    {
        $user = factory(User::class)->create();
        $unassigned = factory(Task::class)->create();
        $otherUsersTask = factory(Task::class)->create(['user_id' => factory(User::class)->create()->id]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $tasks: [ID!]!) {
            updateUser(input: {
                id: $id
                tasksOrUnassigned: { delete: $tasks }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
            'tasks' => [$otherUsersTask->id],
        ])->assertGraphQLErrorMessage("Cannot modify a model that is not related to the given parent: {$otherUsersTask->id}.");

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $tasks: [ID!]!) {
            updateUser(input: {
                id: $id
                tasksOrUnassigned: { delete: $tasks }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
            'tasks' => [$unassigned->id],
        ])->assertGraphQLErrorFree();

        $this->assertNull(Task::find($unassigned->id));
        $this->assertNotNull(Task::find($otherUsersTask->id));
    }

    public function testRelationWithCustomSelect(): void
    {
        $user = factory(User::class)->create();
        $task = factory(Task::class)->create(['user_id' => $user->id]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $tasks: [ID!]!) {
            updateUser(input: {
                id: $id
                taskNames: { delete: $tasks }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
            'tasks' => [$task->id],
        ])->assertGraphQLErrorFree();

        $this->assertNull(Task::find($task->id));
    }

    public function testDuplicatePivotRows(): void
    {
        $family = $this->family('roles');
        $related = $family['related'];
        $parent = $family['parent'];
        $this->assertInstanceOf(User::class, $parent);
        $parent->roles()->attach($related->getKey());

        $this
            ->updateParent($family, 'disconnect', $related->getKey())
            ->assertGraphQLErrorFree();

        $this->assertSame(0, $parent->roles()->count());
    }

    public function testBelongsToManyDisconnectWithCustomRelatedKey(): void
    {
        $company = factory(User::class)->create()->company_id;
        $role = factory(Role::class)->create();
        $role->usersByCompany()->save(User::where('company_id', $company)->firstOrFail());
        $otherCompany = factory(User::class)->create()->company_id;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $companies: [ID!]!) {
            updateRole(input: {
                id: $id
                usersByCompany: { disconnect: $companies }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $role->id,
            'companies' => [$otherCompany],
        ])->assertGraphQLErrorMessage("Cannot modify a model that is not related to the given parent: {$otherCompany}.");

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $companies: [ID!]!) {
            updateRole(input: {
                id: $id
                usersByCompany: { disconnect: $companies }
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $role->id,
            'companies' => [$company],
        ])->assertGraphQLErrorFree();
    }

    public function testUpsertByIdentifyingColumnsOfOtherParentFails(): void
    {
        $this->schema .= $this->identifyingColumnsSchema();

        $user = factory(User::class)->create();
        $otherUsersTask = factory(Task::class)->create([
            'name' => 'existing-task',
            'difficulty' => 1,
            'user_id' => factory(User::class)->create()->id,
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!) {
            updateUserByName(input: {
                id: $id
                tasks: [{ name: "existing-task", difficulty: 2 }]
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
        ])->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: existing-task.');

        $this->assertSame(1, Task::whereKey($otherUsersTask->id)->firstOrFail()->difficulty);
    }

    public function testUpsertByIdentifyingColumnsUpdatesRelatedModel(): void
    {
        $this->schema .= $this->identifyingColumnsSchema();

        $user = factory(User::class)->create();
        factory(Task::class)->create([
            'name' => 'existing-task',
            'difficulty' => 1,
            'user_id' => $user->id,
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!) {
            updateUserByName(input: {
                id: $id
                tasks: [{ name: "existing-task", difficulty: 2 }]
            }) {
                id
            }
        }
        GRAPHQL, [
            'id' => $user->id,
        ])->assertGraphQLErrorFree();

        $this->assertSame(2, $user->tasks()->firstOrFail()->difficulty);
        $this->assertSame(1, Task::count());
    }

    public function testNestedDeleteDirective(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        extend type Mutation {
            updateUserDeletingTasks(
                id: ID!
                deleteTasks: [ID!]! @delete(relation: "tasks")
            ): User @update
        }
        GRAPHQL;

        $family = $this->family('tasks');
        $related = $family['related'];
        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $deleteTasks: [ID!]!) {
            updateUserDeletingTasks(id: $id, deleteTasks: $deleteTasks) {
                id
            }
        }
        GRAPHQL;

        $this->graphQL($query, [
            'id' => $family['parent']->getKey(),
            'deleteTasks' => [self::UNRELATED_ID],
        ])->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: 42.');

        $this->graphQL($query, [
            'id' => $family['parent']->getKey(),
            'deleteTasks' => [$related->getKey()],
        ])->assertGraphQLErrorFree();

        $this->assertNull(Task::find($related->getKey()));
        $this->assertNotNull(Task::find(self::UNRELATED_ID));
    }

    /** @return iterable<array{string}> */
    public static function nestedArgResolverDirectives(): iterable
    {
        yield ['update'];
        yield ['updateMany'];
        yield ['upsert'];
        yield ['upsertMany'];
    }

    #[DataProvider('nestedArgResolverDirectives')]
    public function testNestedArgResolverDirectives(string $directive): void
    {
        $this->schema .= /** @lang GraphQL */ <<<GRAPHQL
        extend type Mutation {
            updateUserWithTasks(
                id: ID!
                tasks: [NamedInput!]! @{$directive}(relation: "tasks")
            ): User @update
        }
        GRAPHQL;

        $family = $this->family('tasks');
        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($id: ID!, $tasks: [NamedInput!]!) {
            updateUserWithTasks(id: $id, tasks: $tasks) {
                id
            }
        }
        GRAPHQL;

        $this->graphQL($query, [
            'id' => $family['parent']->getKey(),
            'tasks' => [['id' => self::UNRELATED_ID, 'name' => 'changed']],
        ])->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent: 42.');

        $this->graphQL($query, [
            'id' => $family['parent']->getKey(),
            'tasks' => [['id' => $family['related']->getKey(), 'name' => 'changed']],
        ])->assertGraphQLErrorFree();

        $this->assertSame('changed', Task::whereKey($family['related']->getKey())->firstOrFail()->name);
    }

    /**
     * @param  array{mutation: string, input: string, parent: Model, field: string, relation: string}  $family
     * @param  int|string|array<int|string>  $id
     */
    private function updateParent(array $family, string $operation, int|string|array $id): TestResponse
    {
        $isMany = in_array($family['relation'], ['tasks', 'images', 'roles', 'tags'], true);
        $ids = is_array($id) ? $id : [$id];

        $payload = match ($operation) {
            'delete' => $isMany ? $ids : $ids[0],
            'disconnect' => $ids,
            default => $isMany
                ? [['id' => $ids[0], $family['field'] => 'changed']]
                : ['id' => $ids[0], $family['field'] => 'changed'],
        };

        return $this->graphQL(/** @lang GraphQL */ "mutation (\$input: {$family['input']}!) { {$family['mutation']}(input: \$input) { id } }", [
            'input' => [
                'id' => $family['parent']->getKey(),
                $family['relation'] => [$operation => $payload],
            ],
        ]);
    }

    /** @param  array{related: Model, parent: Model, relation: string, field: string, relationOf: \Closure}  $family */
    private function assertOutcome(array $family, string $operation, Model $affected): void
    {
        $fresh = $affected::query()->whereKey($affected->getKey())->first();

        match ($operation) {
            'delete' => $this->assertNull($fresh),
            'disconnect' => $this->assertFalse($family['relationOf']()->whereKey($affected->getKey())->exists()),
            default => $this->assertSame('changed', $fresh?->getAttribute($family['field'])),
        };
    }

    /**
     * @return array{
     *     mutation: string,
     *     input: string,
     *     relation: string,
     *     field: string,
     *     parent: Model,
     *     otherParent: Model,
     *     related: Model,
     *     unrelated: Model,
     *     relationOf: \Closure(): (HasOneOrMany<Model, Model, mixed>|BelongsToMany<Model, Model, Pivot, string>),
     * }
     */
    private function family(string $relation): array
    {
        [$parentClass, $mutation, $input, $relatedClass, $field] = match ($relation) {
            'tasks' => [User::class, 'updateUser', 'UpdateUserInput', Task::class, 'name'],
            'roles' => [User::class, 'updateUser', 'UpdateUserInput', Role::class, 'name'],
            'images', 'image' => [Task::class, 'updateTask', 'UpdateTaskInput', Image::class, 'url'],
            'tags' => [Task::class, 'updateTask', 'UpdateTaskInput', Tag::class, 'name'],
            default => [Task::class, 'updateTask', 'UpdateTaskInput', Post::class, 'title'],
        };

        $parent = factory($parentClass)->create();
        $otherParent = factory($parentClass)->create();

        $relationOf = fn (): HasOneOrMany|BelongsToMany => $parent->{$relation}();
        $relationOfOther = fn (): HasOneOrMany|BelongsToMany => $otherParent->{$relation}();

        $related = factory($relatedClass)->make();
        $relationOf()->save($related);

        $unrelated = factory($relatedClass)->make();
        $unrelated->setAttribute($unrelated->getKeyName(), self::UNRELATED_ID);
        $relationOfOther()->save($unrelated);

        return [
            'mutation' => $mutation,
            'input' => $input,
            'relation' => $relation,
            'field' => $field,
            'parent' => $parent,
            'otherParent' => $otherParent,
            'related' => $related,
            'unrelated' => $unrelated,
            'relationOf' => $relationOf,
        ];
    }

    private function identifyingColumnsSchema(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
        extend type Mutation {
            updateUserByName(input: UpdateUserByNameInput! @spread): User @update
        }

        input UpdateUserByNameInput {
            id: ID!
            tasks: [TaskByNameInput!] @upsert(relation: "tasks", identifyingColumns: ["name"])
        }

        input TaskByNameInput {
            name: String!
            difficulty: Int
        }
        GRAPHQL;
    }
}
