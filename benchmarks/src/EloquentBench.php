<?php declare(strict_types=1);

namespace Benchmarks;

use Illuminate\Testing\AssertableJsonString;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;
use Tests\Utils\Models\Comment;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

use function Safe\file_get_contents;

#[Warmup(1)]
final class EloquentBench extends GraphQLBench
{
    private const USERS = 10;

    private const POSTS_PER_USER = 10;

    private const COMMENTS_PER_POST = 3;

    #[Before]
    public function seedDatabase(): void
    {
        $this->bootApplication(file_get_contents(__DIR__ . '/schema.graphql'));
        $this->useSQLiteInMemory();

        for ($userNumber = 1; $userNumber <= self::USERS; ++$userNumber) {
            $user = new User();
            $user->name = "user {$userNumber}";
            $user->save();

            for ($postNumber = 1; $postNumber <= self::POSTS_PER_USER; ++$postNumber) {
                $task = new Task();
                $task->name = "task {$userNumber}.{$postNumber}";
                $task->user()->associate($user);
                $task->save();

                $post = new Post();
                $post->title = "post {$userNumber}.{$postNumber}";
                $post->user()->associate($user);
                $post->task()->associate($task);
                $post->save();

                for ($commentNumber = 1; $commentNumber <= self::COMMENTS_PER_POST; ++$commentNumber) {
                    $comment = new Comment();
                    $comment->comment = "comment {$commentNumber}";
                    $comment->user()->associate($user);
                    $comment->post()->associate($post);
                    $comment->save();
                }
            }
        }
    }

    #[Expected(instructions: '299.8M', cycles: '421.0M', memory: '6.453MiB')]
    public function benchPaginateWithNestedRelations(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
          users(first: 10, orderBy: [{ column: NAME, order: ASC }]) {
            data {
              name
              postsCount
              postsPaginated(first: 3) {
                data {
                  title
                }
              }
              posts {
                title
                task {
                  name
                }
                comments {
                  comment
                  user {
                    name
                  }
                }
              }
            }
            paginatorInfo {
              total
            }
          }
        }
        GRAPHQL, assertResponse: static fn (AssertableJsonString $json) => $json->assertCount(self::USERS, 'data.users.data'));
    }
}
