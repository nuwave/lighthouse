<?php declare(strict_types=1);

namespace Benchmarks;

use Illuminate\Testing\AssertableJsonString;
use Tally\Attribute\Before;
use Tally\Attribute\Expected;
use Tally\Attribute\Warmup;
use Tests\Utils\Models\User;

use function Safe\file_get_contents;

#[Warmup(1)]
final class EloquentMutationBench extends GraphQLBench
{
    private const COMMENTERS = 3;

    private int $createdPosts = 0;

    #[Before]
    public function seedUsers(): void
    {
        $this->bootApplication(file_get_contents(__DIR__ . '/schema.graphql'));
        $this->useSQLiteInMemory();

        for ($userNumber = 1; $userNumber <= self::COMMENTERS; ++$userNumber) {
            $user = new User();
            $user->name = "user {$userNumber}";
            $user->save();
        }
    }

    #[Expected(instructions: '20.17M', cycles: '28.71M', memory: '129.9KiB')]
    public function benchCreateWithNestedRelations(): void
    {
        // Task names are unique
        ++$this->createdPosts;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation ($input: CreatePostInput!) {
          createPost(input: $input) {
            id
            task {
              name
            }
            comments {
              comment
            }
          }
        }
        GRAPHQL, [
            'input' => [
                'title' => 'new post',
                'body' => '  trimmed  ',
                'user' => ['connect' => '1'],
                'task' => ['create' => ['name' => "new task {$this->createdPosts}"]],
                'comments' => [
                    'create' => array_map(
                        static fn (int $userNumber): array => [
                            'comment' => "comment {$userNumber}",
                            'user' => ['connect' => (string) $userNumber],
                        ],
                        range(1, self::COMMENTERS),
                    ),
                ],
            ],
        ], assertResponse: static fn (AssertableJsonString $json) => $json->assertCount(self::COMMENTERS, 'data.createPost.comments'));
    }
}
