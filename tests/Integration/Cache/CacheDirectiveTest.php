<?php declare(strict_types=1);

namespace Tests\Integration\Cache;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Nuwave\Lighthouse\Schema\Validator as SchemaValidator;
use Tests\DBTestCase;
use Tests\Utils\Models\Post;
use Tests\Utils\Models\Team;
use Tests\Utils\Models\User;

final class CacheDirectiveTest extends DBTestCase
{
    protected CacheRepository $cache;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $this->cache = $app->make(CacheRepository::class);
    }

    public function testStoreResolverResultInCache(): void
    {
        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:1:name'));
    }

    public function testCacheKeyIsValidOnFieldDefinition(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
            type User {
                id: ID!
                name: String @cache
                email: String @cacheKey
            }

            type Query {
                user: User @first
            }
        GRAPHQL;

        $schemaValidator = $this->app->make(SchemaValidator::class);

        $schemaValidator->validate();

        $this->expectNotToPerformAssertions();
    }

    public function testPlaceCacheKeyOnAnyField(): void
    {
        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
            'email' => 'foo@bar.com',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache
            email: String @cacheKey
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:foo@bar.com:name'));
    }

    public function testCacheKeyWithRenameDirective(): void
    {
        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
            'email_name' => 'foo@bar.com',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache
            emailName: String @cacheKey @rename(attribute: "email_name")
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:foo@bar.com:name'));
    }

    public function testIDCacheKeyWithRenameDirective(): void
    {
        $this->mockResolver([
            'id_' => 1,
            'name' => 'foobar',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID! @rename(attribute: "id_")
            name: String @cache
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:1:name'));
    }

    public function testStoreResolverResultInPrivateCache(): void
    {
        $user = factory(User::class)->create();
        $this->be($user);
        $cacheKey = "lighthouse:auth:Tests\\Utils\\Models\\User:{$user->getKey()}:User:1:name";

        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache(private: true)
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get($cacheKey));
    }

    public function testSeparatePrivateCacheForIdentitiesOfDifferentClassesWithSameId(): void
    {
        $user = factory(User::class)->make();
        $user->id = 7;
        $user->name = 'user-only';
        $user->save();

        $team = factory(Team::class)->make();
        $team->id = 7;
        $team->name = 'team-only';
        $team->save();

        $this->mockResolver(static fn (): array => [
            'id' => 1,
            'name' => Auth::user()?->getAttribute('name'),
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache(private: true)
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL;

        $this->be($user);
        $this->graphQL($query)->assertExactJson([
            'data' => [
                'user' => [
                    'name' => 'user-only',
                ],
            ],
        ]);

        $this->be($team);
        $this->graphQL($query)->assertExactJson([
            'data' => [
                'user' => [
                    'name' => 'team-only',
                ],
            ],
        ]);

        $this->assertSame('user-only', $this->cache->get('lighthouse:auth:Tests\Utils\Models\User:7:User:1:name'));
        $this->assertSame('team-only', $this->cache->get('lighthouse:auth:Tests\Utils\Models\Team:7:User:1:name'));
    }

    public function testStoreResolverResultInCacheWhenUsingNodeDirective(): void
    {
        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
        }

        type User @node {
            name: String @cache
            posts: [Post!]!
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:1:name'));
    }

    public function testFallsBackToPublicCacheIfUserIsNotAuthenticated(): void
    {
        $this->mockResolver([
            'id' => 1,
            'name' => 'foobar',
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String @cache(private: true)
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                name
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'name' => 'foobar',
                ],
            ],
        ]);

        $this->assertSame('foobar', $this->cache->get('lighthouse:User:1:name'));
    }

    public function testStorePaginateResolverInCache(): void
    {
        factory(User::class, 5)->create();

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            name: String!
        }

        type Query {
            users: [User] @paginate(type: PAGINATOR, model: "User") @cache
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            users(first: 5) {
                paginatorInfo {
                    total
                }
                data {
                    id
                    name
                }
            }
        }
        GRAPHQL);

        $result = $this->cache->get('lighthouse:Query::users:first:5');

        $this->assertInstanceOf(LengthAwarePaginator::class, $result);
        $this->assertCount(5, $result);
    }

    public function testCacheHasManyResolver(): void
    {
        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);

        $posts = factory(Post::class, 3)->make();
        $posts->each(static function (Post $post) use ($user): void {
            $post->user()->associate($user);
            $post->save();
        });

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String
        }

        type User {
            id: ID!
            name: String!
            posts: [Post] @hasMany(type: PAGINATOR) @cache
        }

        type Query {
            user(id: ID! @eq): User @find(model: "User")
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        query ($id: ID!) {
            user(id: $id) {
                id
                name
                posts(first: 3) {
                    data {
                        title
                    }
                }
            }
        }
        GRAPHQL;

        $dbQueryCountForPost = 0;
        DB::listen(static function (QueryExecuted $query) use (&$dbQueryCountForPost): void {
            if (Str::contains(self::withoutIdentifierQuotes($query->sql), 'select * from posts')) {
                ++$dbQueryCountForPost;
            }
        });

        $firstResponse = $this->graphQL($query, [
            'id' => $user->getKey(),
        ]);

        $posts = $this->cache->get("lighthouse:User:{$user->getKey()}:posts:first:3");
        $this->assertInstanceOf(LengthAwarePaginator::class, $posts);
        $this->assertCount(3, $posts);

        $cachedResponse = $this->graphQL($query, [
            'id' => $user->getKey(),
        ]);

        $this->assertSame(1, $dbQueryCountForPost, 'This query should only run once and be cached on the second run.');
        $this->assertSame(
            $firstResponse->json(),
            $cachedResponse->json(),
        );
    }

    public function testAttachTagsToCache(): void
    {
        config(['lighthouse.cache_directive_tags' => true]);

        $user = factory(User::class)->create();
        $this->assertInstanceOf(User::class, $user);
        $posts = factory(Post::class, 3)->make();
        $posts->each(static function (Post $post) use ($user): void {
            $post->user()->associate($user);
            $post->save();
        });

        $tags = ["lighthouse:User:{$user->id}", "lighthouse:User:{$user->id}:posts"];

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            id: ID!
            title: String
        }

        type User {
            id: ID!
            name: String!
            posts: [Post] @hasMany(type: PAGINATOR) @cache
        }

        type Query {
            user(id: ID! @eq): User @find(model: "User") @cache
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        query ($id: ID!) {
            user(id: $id) {
                id
                name
                posts(first: 3) {
                    data {
                        title
                    }
                }
            }
        }
        GRAPHQL;

        $dbQueryCountForPost = 0;
        DB::listen(static function (QueryExecuted $query) use (&$dbQueryCountForPost): void {
            if (Str::contains(self::withoutIdentifierQuotes($query->sql), 'select * from posts')) {
                ++$dbQueryCountForPost;
            }
        });

        $firstResponse = $this->graphQL($query, [
            'id' => $user->getKey(),
        ]);

        $posts = $this->cache
            ->tags($tags)
            ->get("lighthouse:User:{$user->getKey()}:posts:first:3");
        $this->assertInstanceOf(LengthAwarePaginator::class, $posts);
        $this->assertCount(3, $posts);

        $cachedResponse = $this->graphQL($query, [
            'id' => $user->getKey(),
        ]);

        $this->assertSame(1, $dbQueryCountForPost, 'This query should only run once and be cached on the second run.');
        $this->assertSame(
            $firstResponse->json(),
            $cachedResponse->json(),
        );
    }

    public function testUseFalsyResultsInCache(): void
    {
        $this->mockResolver([
            'id' => 1,
            'field_boolean' => true,
            'field_string' => 'value',
            'field_integer' => 1,
        ]);

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type User {
            id: ID!
            field_boolean: Boolean @cache
            field_string: String @cache
            field_integer: Int @cache
        }

        type Query {
            user: User @mock
        }
        GRAPHQL;

        $this->cache->setMultiple([
            'lighthouse:User:1:field_boolean' => false,
            'lighthouse:User:1:field_string' => '',
            'lighthouse:User:1:field_integer' => 0,
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            user {
                field_boolean
                field_string
                field_integer
            }
        }
        GRAPHQL)->assertJson([
            'data' => [
                'user' => [
                    'field_boolean' => false,
                    'field_string' => '',
                    'field_integer' => 0,
                ],
            ],
        ]);
    }
}
