<?php declare(strict_types=1);

namespace Tests\Integration\SoftDeletes;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Nuwave\Lighthouse\SoftDeletes\ForceDeleteDirective;
use Tests\DBTestCase;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;
use Tests\Utils\Policies\UserPolicy;

final class ForceDeleteDirectiveTest extends DBTestCase
{
    public function testForceDeletesTaskAndReturnsIt(): void
    {
        $task = factory(Task::class)->create();
        $this->assertInstanceOf(Task::class, $task);

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
        }

        type Mutation {
            forceDeleteTask(id: ID! @whereKey): Task @forceDelete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            forceDeleteTask(id: {$task->id}) {
                id
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'forceDeleteTask' => [
                    'id' => $task->id,
                ],
            ],
        ]);

        $this->assertCount(0, Task::withTrashed()->get());
    }

    public function testForceDeletesDeletedTaskAndReturnsIt(): void
    {
        $task = factory(Task::class)->create();
        $task->delete();

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
        }

        type Mutation {
            forceDeleteTask(id: ID! @whereKey): Task @forceDelete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            forceDeleteTask(id: {$task->id}) {
                id
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'forceDeleteTask' => [
                    'id' => $task->id,
                ],
            ],
        ]);

        $this->assertCount(0, Task::withTrashed()->get());
    }

    public function testForceDeletesMultipleTasksAndReturnsThem(): void
    {
        $tasks = factory(Task::class, 2)->create();
        $this->assertInstanceOf(EloquentCollection::class, $tasks);

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String
        }

        type Mutation {
            forceDeleteTasks(id: [ID!]! @whereKey): [Task!]! @forceDelete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            forceDeleteTasks(id: [{$tasks[0]->getKey()}, {$tasks[1]->getKey()}]) {
                name
            }
        }
        GRAPHQL)->assertJsonCount(2, 'data.forceDeleteTasks');

        $this->assertCount(0, Task::withTrashed()->get());
    }

    public function testDirectiveIncludesTrashedModelsWhenUsingForceDelete(): void
    {
        $user = new User();
        $user->name = UserPolicy::ADMIN;
        $user->save();
        $this->be($user);

        $task = factory(Task::class)->make();
        $user->tasks()->save($task);
        $task->delete();

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String
        }

        type Mutation {
            forceDeleteTasks(id: ID! @whereKey): Task!
                @can(ability: "delete", query: true)
                @forceDelete
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            forceDeleteTasks(id: {$task->id}) {
                name
            }
        }
        GRAPHQL)->assertJsonCount(1, 'data.forceDeleteTasks');

        $this->assertCount(0, Task::withTrashed()->get());
    }

    public function testDirectiveUsesExplicitTrashedArgument(): void
    {
        $user = new User();
        $user->name = UserPolicy::ADMIN;
        $user->save();
        $this->be($user);

        $task = factory(Task::class)->make();
        $user->tasks()->save($task);
        $task->delete();

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String
        }

        type Mutation {
            forceDeleteTasks(id: ID! @whereKey): Task!
                @can(ability: "delete", query: true)
                @forceDelete
                # The order has to be like this, otherwise @forceDelete will throw
                @softDeletes
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        mutation {
            forceDeleteTasks(id: {$task->id}, trashed: WITH) {
                name
            }
        }
        GRAPHQL)->assertJsonCount(1, 'data.forceDeleteTasks');

        $this->assertCount(0, Task::withTrashed()->get());
    }

    public function testRejectsUsingDirectiveWithNonSoftDeleteModels(): void
    {
        $this->expectExceptionMessage(ForceDeleteDirective::MODEL_NOT_USING_SOFT_DELETES);
        $this->buildSchema(/** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
        }

        type Query {
            deleteUser(id: ID! @whereKey): User @forceDelete
        }
        GRAPHQL);
    }
}
