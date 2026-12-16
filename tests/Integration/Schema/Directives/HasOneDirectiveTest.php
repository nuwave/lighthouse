<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Tests\DBTestCase;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Task;

final class HasOneDirectiveTest extends DBTestCase
{
    public function testQueryHasOneRelationship(): void
    {
        // Task with no post
        factory(Task::class)->create();

        // Creates a task and assigns it to this post
        $post = factory(Post::class)->create();
        $this->assertInstanceOf(Post::class, $post);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: Int
        }

        type Task {
            post: Post @hasOne
        }

        type Query {
            tasks: [Task!]! @all
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            tasks {
                post {
                    id
                }
            }
        }
        GRAPHQL)->assertSimilarJson([
            'data' => [
                'tasks' => [
                    [
                        'post' => null,
                    ],
                    [
                        'post' => [
                            'id' => $post->id,
                        ],
                    ],
                ],
            ],
        ]);
    }
}
