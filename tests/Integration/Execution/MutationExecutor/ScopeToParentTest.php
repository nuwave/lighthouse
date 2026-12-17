<?php declare(strict_types=1);

namespace Tests\Integration\Execution\MutationExecutor;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DBTestCase;
use Tests\Utils\Models\Company;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Role;
use Tests\Utils\Models\Tag;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class ScopeToParentTest extends DBTestCase
{
    protected string $schema = /** @lang GraphQL */ <<<'GRAPHQL'
    type User {
        id: ID!
    }

    type Task {
        id: ID!
    }

    type Role {
        id: ID!
    }

    type Mutation {
        updateUser(input: UpdateUserInput! @spread): User @update
        updateTask(input: UpdateTaskInput! @spread): Task @update
        updateRole(input: UpdateRoleInput! @spread): Role @update
        updateUserWithDirectives(input: UserDirectivesInput! @spread): User @update
    }

    input UpdateUserInput {
        id: ID!
        tasks: NameRelation
        taskNames: NameRelation
        tasksOrUnassigned: NameRelation
        roles: NameRelation
    }

    input UpdateTaskInput {
        id: ID!
        post: PostRelation
        image: ImageRelation
        images: ImagesRelation
        tags: NameRelation
        user: UserBelongsTo
    }

    input UpdateRoleInput {
        id: ID!
        usersByCompany: DisconnectRelation
    }

    input UserDirectivesInput {
        id: ID!
        deleteTasks: [ID!] @delete(relation: "tasks")
        updateTask: NameInput @update(relation: "tasks")
        upsertTask: NameInput @upsert(relation: "tasks")
        updateTasks: [NameInput!] @updateMany(relation: "tasks")
        upsertTasks: [NameInput!] @upsertMany(relation: "tasks")
    }

    input NameRelation {
        update: [NameInput!]
        upsert: [NameInput!]
        delete: [ID!]
        connect: [ID!]
        disconnect: [ID!]
    }

    input PostRelation {
        update: PostInput
        upsert: PostInput
        delete: ID
    }

    input ImageRelation {
        update: ImageInput
        upsert: ImageInput
        delete: ID
    }

    input ImagesRelation {
        update: [ImageInput!]
        upsert: [ImageInput!]
        delete: [ID!]
        disconnect: [ID!]
    }

    input DisconnectRelation {
        disconnect: [ID!]
    }

    input UserBelongsTo {
        update: UserInput
    }

    input NameInput {
        id: ID!
        name: String
    }

    input PostInput {
        id: ID!
        title: String
    }

    input ImageInput {
        id: ID!
        url: String
    }

    input UserInput {
        id: ID!
        name: String
    }
    GRAPHQL . self::PLACEHOLDER_QUERY;

    /** @return iterable<string, array{string, string}> */
    public static function relationOperations(): iterable
    {
        foreach (['tasks', 'roles', 'images', 'tags'] as $relation) {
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

    /** @dataProvider relationOperations */
    #[DataProvider('relationOperations')]
    public function testModifiesRelatedModel(string $relation, string $operation): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $parent = $this->makeParent($relation);
        $related = $this->attachRelated($parent, $relation);

        $this->nestedMutation($parent, $relation, $operation, $related)
            ->assertGraphQLErrorFree();

        $this->assertModified($parent, $relation, $operation, $related);
    }

    /** @dataProvider relationOperations */
    #[DataProvider('relationOperations')]
    public function testRejectsUnrelatedModel(string $relation, string $operation): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $parent = $this->makeParent($relation);
        $otherParent = $this->makeParent($relation);
        $unrelated = $this->attachRelated($otherParent, $relation);

        $this->nestedMutation($parent, $relation, $operation, $unrelated)
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertUnchanged($otherParent, $relation, $unrelated);
    }

    /** @dataProvider relationOperations */
    #[DataProvider('relationOperations')]
    public function testModifiesUnrelatedModelWhenOptionIsOff(string $relation, string $operation): void
    {
        $parent = $this->makeParent($relation);
        $otherParent = $this->makeParent($relation);
        $unrelated = $this->attachRelated($otherParent, $relation);

        $this->nestedMutation($parent, $relation, $operation, $unrelated)
            ->assertGraphQLErrorFree();

        if ($operation === 'disconnect' && in_array($relation, ['roles', 'tags'], true)) {
            $this->assertUnchanged($otherParent, $relation, $unrelated);
        } else {
            $this->assertModified($otherParent, $relation, $operation, $unrelated);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function updatingDirectives(): iterable
    {
        yield '@update' => ['updateTask: {id: %d, name: "changed"}'];
        yield '@upsert' => ['upsertTask: {id: %d, name: "changed"}'];
        yield '@updateMany' => ['updateTasks: [{id: %d, name: "changed"}]'];
        yield '@upsertMany' => ['upsertTasks: [{id: %d, name: "changed"}]'];
    }

    /** @return iterable<string, array{string}> */
    public static function directives(): iterable
    {
        yield '@delete' => ['deleteTasks: [%d]'];
        yield from self::updatingDirectives();
    }

    public function testDeleteDirectiveDeletesRelatedTask(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $task = $this->attachTask($user);

        $this->directiveMutation($user, 'deleteTasks: [%d]', $task)
            ->assertGraphQLErrorFree();

        $this->assertNull(Task::find($task->id));
    }

    /** @dataProvider updatingDirectives */
    #[DataProvider('updatingDirectives')]
    public function testUpdatingDirectiveUpdatesRelatedTask(string $input): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $task = $this->attachTask($user);

        $this->directiveMutation($user, $input, $task)
            ->assertGraphQLErrorFree();

        $this->assertSame('changed', $task->refresh()->name);
    }

    /** @dataProvider directives */
    #[DataProvider('directives')]
    public function testDirectiveRejectsUnrelatedTask(string $input): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->directiveMutation($user, $input, $unrelated)
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertNotNull(Task::find($unrelated->id));
        $this->assertNotSame('changed', $unrelated->refresh()->name);
    }

    public function testDeleteDirectiveDeletesUnrelatedTaskWhenOptionIsOff(): void
    {
        $user = factory(User::class)->create();
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->directiveMutation($user, 'deleteTasks: [%d]', $unrelated)
            ->assertGraphQLErrorFree();

        $this->assertNull(Task::find($unrelated->id));
    }

    /** @dataProvider updatingDirectives */
    #[DataProvider('updatingDirectives')]
    public function testUpdatingDirectiveUpdatesUnrelatedTaskWhenOptionIsOff(string $input): void
    {
        $user = factory(User::class)->create();
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->directiveMutation($user, $input, $unrelated)
            ->assertGraphQLErrorFree();

        $this->assertSame('changed', $unrelated->refresh()->name);
    }

    public function testChecksAllDeletedIDsBeforeDeletingAny(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $own = $this->attachTask($user);
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasks: {delete: [{$own->id}, {$unrelated->id}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertNotNull(Task::find($own->id));
        $this->assertNotNull(Task::find($unrelated->id));
    }

    public function testChecksAllDisconnectedIDsBeforeDisconnectingAny(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $own = $this->attachRole($user);
        $unrelated = $this->attachRole(factory(User::class)->create());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, roles: {disconnect: [{$own->id}, {$unrelated->id}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertTrue($user->roles()->whereKey($own->id)->exists());
    }

    public function testScopesRelationWithUnbracketedOrWhere(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $this->attachTask($user);
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasksOrUnassigned: {delete: [{$unrelated->id}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertNotNull(Task::find($unrelated->id));
    }

    public function testScopesRelationWithCustomSelect(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $own = $this->attachTask($user);
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, taskNames: {delete: [{$unrelated->id}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');
        $this->assertNotNull(Task::find($unrelated->id));

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, taskNames: {delete: [{$own->id}]}}) { id } }")
            ->assertGraphQLErrorFree();
        $this->assertNull(Task::find($own->id));
    }

    public function testDeletesRoleWithDuplicatePivotRows(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $role = $this->attachRole($user);
        $user->roles()->attach($role);

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, roles: {delete: [{$role->id}]}}) { id } }")
            ->assertGraphQLErrorFree();

        $this->assertNull(Role::find($role->id));
    }

    public function testDisconnectsManyToManyWithCustomRelatedKey(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $role = factory(Role::class)->create();
        $user = factory(User::class)->make();
        $user->company()->associate(factory(Company::class)->create());
        $user->save();
        $role->usersByCompany()->attach($user->company_id);
        $unrelatedUser = factory(User::class)->make();
        $unrelatedUser->company()->associate(factory(Company::class)->create());
        $unrelatedUser->save();

        $this->graphQL(/** @lang GraphQL */ "mutation { updateRole(input: {id: {$role->id}, usersByCompany: {disconnect: [{$unrelatedUser->company_id}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');
        $this->assertCount(1, $role->usersByCompany()->get());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateRole(input: {id: {$role->id}, usersByCompany: {disconnect: [{$user->company_id}]}}) { id } }")
            ->assertGraphQLErrorFree();
        $this->assertCount(0, $role->usersByCompany()->get());
    }

    public function testUpsertCreatesModelWithIDThatExistsNowhere(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasks: {upsert: [{id: 987654, name: \"new\"}]}}) { id } }")
            ->assertGraphQLErrorFree();

        $task = Task::findOrFail(987654);
        $this->assertSame($user->id, $task->user_id);
    }

    public function testUpsertRejectsSoftDeletedModelOfOtherParent(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $unrelated = $this->attachTask(factory(User::class)->create());
        $unrelated->delete();

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasks: {upsert: [{id: {$unrelated->id}, name: \"changed\"}]}}) { id } }")
            ->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');

        $this->assertNotSame('changed', Task::withTrashed()->findOrFail($unrelated->id)->name);
    }

    public function testConnectAndBelongsToUpdateStayUnscoped(): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $user = factory(User::class)->create();
        $unrelated = $this->attachTask(factory(User::class)->create());

        $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasks: {connect: [{$unrelated->id}]}}) { id } }")
            ->assertGraphQLErrorFree();
        $this->assertTrue($user->tasks()->whereKey($unrelated->id)->exists());

        $otherUser = factory(User::class)->create();
        $task = factory(Task::class)->create();

        $this->graphQL(/** @lang GraphQL */ "mutation { updateTask(input: {id: {$task->id}, user: {update: {id: {$otherUser->id}, name: \"changed\"}}}) { id } }")
            ->assertGraphQLErrorFree();
        $this->assertSame('changed', $otherUser->refresh()->name);
    }

    /** @dataProvider identifyingColumnMatchOwners */
    #[DataProvider('identifyingColumnMatchOwners')]
    public function testUpsertByIdentifyingColumnIsScopedToParent(bool $ownMatch): void
    {
        config(['lighthouse.nested_mutations_scope_to_parent' => true]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Mutation {
            updateUser(input: UpdateUserInput! @spread): User @update
        }

        input UpdateUserInput {
            id: ID!
            tasks: [TaskInput!] @upsert(relation: "tasks", identifyingColumns: ["name"])
        }

        input TaskInput {
            name: String!
            difficulty: Int
        }
        GRAPHQL . self::PLACEHOLDER_QUERY;

        $user = factory(User::class)->create();
        $owner = $ownMatch
            ? $user
            : factory(User::class)->create();
        $existing = $this->attachTask($owner);
        $existing->difficulty = 1;
        $existing->save();

        $response = $this->graphQL(/** @lang GraphQL */ "mutation { updateUser(input: {id: {$user->id}, tasks: [{name: \"{$existing->name}\", difficulty: 2}]}) { id } }");

        if ($ownMatch) {
            $response->assertGraphQLErrorFree();
            $this->assertSame(2, $existing->refresh()->difficulty);
        } else {
            $response->assertGraphQLErrorMessage('Cannot modify a model that is not related to the given parent.');
            $this->assertSame(1, $existing->refresh()->difficulty);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function identifyingColumnMatchOwners(): iterable
    {
        yield 'match of the parent is updated' => [true];
        yield 'match of other parent is rejected' => [false];
    }

    private function makeParent(string $relation): Model
    {
        return in_array($relation, ['tasks', 'roles'], true)
            ? factory(User::class)->create()
            : factory(Task::class)->create();
    }

    private function attachTask(User $user): Task
    {
        $task = factory(Task::class)->make();
        $user->tasks()->save($task);

        return $task;
    }

    private function attachRole(User $user): Role
    {
        $role = factory(Role::class)->make();
        $user->roles()->save($role);

        return $role;
    }

    private function attachRelated(Model $parent, string $relation): Model
    {
        $related = match ($relation) {
            'tasks' => factory(Task::class)->make(),
            'roles' => factory(Role::class)->make(),
            'post' => factory(Post::class)->make(),
            'image', 'images' => factory(Image::class)->make(),
            'tags' => factory(Tag::class)->make(),
            default => throw new \InvalidArgumentException("Unknown relation {$relation}."),
        };
        $this->relationOf($parent, $relation)->save($related);

        return $related;
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasOneOrMany<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model, mixed>|\Illuminate\Database\Eloquent\Relations\BelongsToMany<\Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Model, \Illuminate\Database\Eloquent\Relations\Pivot> */
    private function relationOf(Model $parent, string $relation): HasOneOrMany|BelongsToMany
    {
        $relationInstance = $parent->{$relation}(); // @phpstan-ignore method.notFound
        assert($relationInstance instanceof HasOneOrMany || $relationInstance instanceof BelongsToMany);

        return $relationInstance;
    }

    private function nestedMutation(Model $parent, string $relation, string $operation, Model $related): TestResponse
    {
        $mutation = $parent instanceof User
            ? 'updateUser'
            : 'updateTask';
        $attribute = $this->attributeOf($relation);
        $nested = match ($operation) {
            'delete', 'disconnect' => "{$operation}: {$related->getKey()}",
            default => "{$operation}: {id: {$related->getKey()}, {$attribute}: \"changed\"}",
        };

        return $this->graphQL(/** @lang GraphQL */ "mutation { {$mutation}(input: {id: {$parent->getKey()}, {$relation}: {{$nested}}}) { id } }");
    }

    private function assertModified(Model $parent, string $relation, string $operation, Model $related): void
    {
        $key = $related->getKey();

        match ($operation) {
            'delete' => $this->assertNull($related::find($key)),
            'disconnect' => $this->assertFalse($this->relationOf($parent, $relation)->whereKey($key)->exists()),
            default => $this->assertSame('changed', $related->refresh()->getAttribute($this->attributeOf($relation))),
        };
    }

    private function assertUnchanged(Model $parent, string $relation, Model $related): void
    {
        $this->assertTrue($this->relationOf($parent, $relation)->whereKey($related->getKey())->exists());
        $this->assertNotSame('changed', $related->refresh()->getAttribute($this->attributeOf($relation)));
    }

    private function attributeOf(string $relation): string
    {
        return match ($relation) {
            'post' => 'title',
            'image', 'images' => 'url',
            default => 'name',
        };
    }

    private function directiveMutation(User $user, string $input, Task $task): TestResponse
    {
        $argument = sprintf($input, $task->id);

        return $this->graphQL(/** @lang GraphQL */ "mutation { updateUserWithDirectives(input: {id: {$user->id}, {$argument}}) { id } }");
    }
}
