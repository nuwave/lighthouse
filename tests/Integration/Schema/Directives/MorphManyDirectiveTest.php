<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Collection;
use Nuwave\Lighthouse\Pagination\PaginationArgs;
use Tests\DBTestCase;
use Tests\Utils\Models\Image;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Task;
use Tests\Utils\Models\User;

final class MorphManyDirectiveTest extends DBTestCase
{
    use WithFaker;

    /**
     * The authenticated user.
     *
     * @var User
     */
    protected $user;

    /** @var Task */
    protected $task;

    /** @var \Illuminate\Support\Collection<int, \Tests\Utils\Models\Image> */
    protected $taskImages;

    /** @var Post */
    protected $post;

    /** @var \Illuminate\Support\Collection<int, \Tests\Utils\Models\Image> */
    protected $postImages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $this->user);

        $this->task = factory(Task::class)->make();
        $this->assertInstanceOf(Task::class, $this->task);
        $this->task->user()->associate($this->user);
        $this->task->save();

        $this->taskImages = Collection::times(10, function (): Image {
            $image = factory(Image::class)->make();
            $this->assertInstanceOf(Image::class, $image);
            $image->imageable()->associate($this->task);
            $image->save();

            return $image;
        });

        $this->post = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $this->post);
        $this->post->user()->associate($this->user);
        $this->post->save();

        $this->postImages = Collection::times(
            $this->faker()->numberBetween(1, 10),
            function (): Image {
                $image = factory(Image::class)->make();
                $this->assertInstanceOf(Image::class, $image);
                $image->imageable()->associate($this->post);
                $image->save();

                return $image;
            },
        );
    }

    public function testQueryMorphManyRelationship(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            images: [Image!] @morphMany
        }

        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find

            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            post(id: {$this->post->id}) {
                id
                title
                images {
                    id
                }
            }

            task (id: {$this->task->id}) {
                id
                name
                images {
                    id
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'post' => [
                    'id' => $this->post->id,
                    'title' => $this->post->title,
                    'images' => $this->postImages
                        ->map(static fn (Image $image): array => [
                            'id' => $image->id,
                        ])
                        ->toArray(),
                ],
                'task' => [
                    'id' => $this->task->id,
                    'name' => $this->task->name,
                    'images' => $this->taskImages
                        ->map(static fn (Image $image): array => [
                            'id' => $image->id,
                        ])
                        ->toArray(),
                ],
            ],
        ])->assertJsonCount($this->postImages->count(), 'data.post.images')
            ->assertJsonCount($this->taskImages->count(), 'data.task.images');
    }

    public function testQueryMorphManyPaginator(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            imagesPaginated: [Image!] @morphMany(type: PAGINATOR, relation: "images")
            imagesSimplePaginated: [Image!] @morphMany(type: SIMPLE, relation: "images")
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            post(id: {$this->post->id}) {
                id
                title
                imagesPaginated(first: 10) {
                    data {
                        id
                    }
                }
                imagesSimplePaginated(first: 10) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'post' => [
                    'id' => $this->post->id,
                    'title' => $this->post->title,
                    'imagesPaginated' => [
                        'data' => $this->postImages
                            ->map(static fn (Image $image): array => [
                                'id' => $image->id,
                            ])
                            ->toArray(),
                    ],
                ],
            ],
        ])->assertJsonCount($this->postImages->count(), 'data.post.imagesPaginated.data')
            ->assertJsonCount($this->postImages->count(), 'data.post.imagesSimplePaginated.data');
    }

    public function testQueryMorphManyPaginatorAllowUnlimitedWithMultipleParents(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            images: [Image!]! @morphMany(type: PAGINATOR, allowUnlimited: true)
        }

        type Image {
            id: ID!
        }

        type Query {
            posts: [Post!]! @all
        }
        GRAPHQL;

        $postWithImage = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $postWithImage);
        $postWithImage->user()->associate($this->user);
        $postWithImage->save();

        $image = factory(Image::class)->make();
        $this->assertInstanceOf(Image::class, $image);
        $image->imageable()->associate($postWithImage);
        $image->save();

        $postWithoutImages = factory(Post::class)->make();
        $this->assertInstanceOf(Post::class, $postWithoutImages);
        $postWithoutImages->user()->associate($this->user);
        $postWithoutImages->save();

        // The images of the task must not be loaded for the post with the same ID
        $this->assertSame($this->task->id, $this->post->id);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            posts {
                id
                images(first: null) {
                    paginatorInfo {
                        total
                    }
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'posts' => [
                    [
                        'id' => (string) $this->post->id,
                        'images' => [
                            'paginatorInfo' => [
                                'total' => $this->postImages->count(),
                            ],
                            'data' => $this->postImages
                                ->map(static fn (Image $image): array => [
                                    'id' => (string) $image->id,
                                ])
                                ->all(),
                        ],
                    ],
                    [
                        'id' => (string) $postWithImage->id,
                        'images' => [
                            'paginatorInfo' => [
                                'total' => 1,
                            ],
                            'data' => [
                                [
                                    'id' => (string) $image->id,
                                ],
                            ],
                        ],
                    ],
                    [
                        'id' => (string) $postWithoutImages->id,
                        'images' => [
                            'paginatorInfo' => [
                                'total' => 0,
                            ],
                            'data' => [],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testPaginatorTypeIsLimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            images: [Image!] @morphMany(type: PAGINATOR, maxCount: 3)
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            post(id: {$this->post->id}) {
                id
                title
                images(first: 10) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(3, 10),
            $result->json('errors.0.message'),
        );
    }

    public function testPaginatorTypeIsLimitedToMaxCountFromConfig(): void
    {
        config(['lighthouse.pagination.max_count' => 2]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            images: [Image!] @morphMany(type: PAGINATOR)
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            post(id: {$this->post->id}) {
                id
                title
                images(first: 10) {
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(2, 10),
            $result->json('errors.0.message'),
        );
    }

    public function testPaginatorTypeIsUnlimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            images: [Image!] @morphMany(type: PAGINATOR, maxCount: null)
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<GRAPHQL
            {
                post(id: {$this->post->id}) {
                    id
                    title
                    images(first: 10) {
                        data {
                            id
                        }
                    }
                }
            }
            GRAPHQL)
            ->assertGraphQLErrorFree();
    }

    public function testHandlesPaginationWithCountZero(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String!
            images: [Image!] @morphMany(type: PAGINATOR)
        }

        type Image {
            id: ID!
        }

        type Query {
            post (
                id: ID! @eq
            ): Post @find
        }
        GRAPHQL;

        $this
            ->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
            query ($id: ID!) {
                post(id: $id) {
                    images(first: 0) {
                        data {
                            id
                        }
                        paginatorInfo {
                            count
                            currentPage
                            firstItem
                            hasMorePages
                            lastItem
                            lastPage
                            perPage
                        }
                    }
                }
            }
            GRAPHQL, [
                'id' => $this->post->id,
            ])
            ->assertExactJson([
                'data' => [
                    'post' => [
                        'images' => [
                            'data' => [],
                            'paginatorInfo' => [
                                'count' => 0,
                                'currentPage' => 1,
                                'firstItem' => null,
                                'hasMorePages' => false,
                                'lastItem' => null,
                                'lastPage' => 0,
                                'perPage' => 0,
                            ],
                        ],
                    ],
                ],
            ]);
    }

    public function testQueryMorphManyPaginatorWithADefaultCount(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany(type: PAGINATOR, defaultCount: 3)
        }

        type Image {
            id: ID!
        }

        type Query {
            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            task(id: {$this->task->id}) {
                id
                name
                images {
                    paginatorInfo {
                        count
                        hasMorePages
                        total
                    }
                    data {
                        id
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'task' => [
                    'id' => $this->task->id,
                    'name' => $this->task->name,
                    'images' => [
                        'paginatorInfo' => [
                            'count' => 3,
                            'hasMorePages' => true,
                            'total' => 10,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(3, 'data.task.images.data');
    }

    public function testQueryMorphManyRelayConnection(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany(type: CONNECTION)
        }

        type Image {
            id: ID!
        }

        type Query {
            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            task(id: {$this->task->id}) {
                id
                name
                images(first: 3) {
                    pageInfo {
                        hasNextPage
                    }
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'task' => [
                    'id' => $this->task->id,
                    'name' => $this->task->name,
                    'images' => [
                        'pageInfo' => [
                            'hasNextPage' => true,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(3, 'data.task.images.edges');
    }

    public function testRelayTypeIsLimitedByMaxCountFromDirective(): void
    {
        config(['lighthouse.pagination.max_count' => 1]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany(type: CONNECTION, maxCount: 3)
        }

        type Image {
            id: ID!
        }

        type Query {
            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            task(id: {$this->task->id}) {
                id
                name
                images(first: 10) {
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(3, 10),
            $result->json('errors.0.message'),
        );
    }

    public function testRelayTypeIsLimitedToMaxCountFromConfig(): void
    {
        config(['lighthouse.pagination.max_count' => 2]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany(type: CONNECTION)
        }

        type Image {
            id: ID!
        }

        type Query {
            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $result = $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            task(id: {$this->task->id}) {
                id
                name
                images(first: 10) {
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL);

        $this->assertSame(
            PaginationArgs::requestedTooManyItems(2, 10),
            $result->json('errors.0.message'),
        );
    }

    public function testQueryMorphManyRelayConnectionWithADefaultCount(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Task {
            id: ID!
            name: String!
            images: [Image!] @morphMany(type: CONNECTION, defaultCount: 3)
        }

        type Image {
            id: ID!
        }

        type Query {
            task (
                id: ID! @eq
            ): Task @find
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<GRAPHQL
        {
            task(id: {$this->task->id}) {
                id
                name
                images {
                    pageInfo {
                        hasNextPage
                    }
                    edges {
                        node {
                            id
                        }
                    }
                }
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'task' => [
                    'id' => $this->task->id,
                    'name' => $this->task->name,
                    'images' => [
                        'pageInfo' => [
                            'hasNextPage' => true,
                        ],
                    ],
                ],
            ],
        ])->assertJsonCount(3, 'data.task.images.edges');
    }
}
