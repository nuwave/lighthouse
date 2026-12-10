<?php declare(strict_types=1);

namespace Tests\Integration\Subscriptions;

use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\Type;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use Nuwave\Lighthouse\Subscriptions\BroadcastDriverManager;
use Nuwave\Lighthouse\Subscriptions\Broadcasters\LogBroadcaster;
use Nuwave\Lighthouse\Subscriptions\Storage\CacheStorageManager;
use Nuwave\Lighthouse\Subscriptions\Subscriber;
use Nuwave\Lighthouse\Testing\TestsSubscriptions;
use Tests\EnablesSubscriptionServiceProvider;
use Tests\TestCase;
use Tests\TestsRedis;
use Tests\Utils\Models\User;

final class SubscriptionTest extends TestCase
{
    use EnablesSubscriptionServiceProvider;
    use TestsSubscriptions;
    use TestsRedis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTestsSubscriptions();

        $this->registerMockResolver(static fn (mixed $root, array $args): array => $args, 'default');

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Post {
            title: String!
            body: String @guard
        }

        enum PostStatus {
            PUBLISHED @enum(value: "published")
            DELETED @enum(value: "deleted")
        }

        input PostFilter {
            statuses: [PostStatus!]!
        }

        type Subscription {
            onPostCreated: Post
            onPostUpdated(filter: PostFilter!): Post
                @subscription(class: "Tests\\Utils\\Subscriptions\\OnPostCreated")
        }

        type Mutation {
            createPost(title: String!, body: String): Post
                @mock
                @broadcast(subscription: "onPostCreated")

            updatePost(title: String!): Post
                @mock
                @broadcast(subscription: "onPostUpdated")
        }

        type Query {
            foo: String
        }
        GRAPHQL;
    }

    public function testSendsSubscriptionChannelInResponse(): void
    {
        $response = $this->subscribe();

        $cache = $this->app->make(CacheStorageManager::class);

        $subscriber = $cache->subscribersByTopic('ON_POST_CREATED')->first();

        $this->assertInstanceOf(Subscriber::class, $subscriber);
        $response->assertExactJson(
            $this->buildResponse('onPostCreated', $subscriber->channel),
        );
    }

    public function testSendsSubscriptionChannelForCustomRootTypeName(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        schema {
            query: Query
            subscription: RootSubscription
        }

        type Post {
            title: String!
        }

        type RootSubscription {
            onPostCreated: Post
        }

        type Query {
            foo: String
        }
        GRAPHQL;

        $response = $this->subscribe();

        $cache = $this->app->make(CacheStorageManager::class);

        $subscriber = $cache->subscribersByTopic('ON_POST_CREATED')->first();

        $this->assertInstanceOf(Subscriber::class, $subscriber);
        $response->assertExactJson(
            $this->buildResponse('onPostCreated', $subscriber->channel),
        );
    }

    public function testSendsSubscriptionChannelInBatchedResponse(): void
    {
        $response = $this->postGraphQL([
            [
                'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                    subscription OnPostCreated1 {
                        onPostCreated {
                            title
                        }
                    }
                    GRAPHQL,
            ],
            [
                'query' => /** @lang GraphQL */ <<<'GRAPHQL'
                    subscription OnPostCreated2 {
                        onPostCreated {
                            title
                        }
                    }
                    GRAPHQL,
            ],
        ]);

        $cache = $this->app->make(CacheStorageManager::class);

        $subscribers = $cache->subscribersByTopic('ON_POST_CREATED');
        $this->assertCount(2, $subscribers);

        $subscriber1 = $subscribers[0];
        $this->assertInstanceOf(Subscriber::class, $subscriber1);

        $subscriber2 = $subscribers[1];
        $this->assertInstanceOf(Subscriber::class, $subscriber2);

        $response->assertExactJson([
            $this->buildResponse('onPostCreated', $subscriber1->channel),
            $this->buildResponse('onPostCreated', $subscriber2->channel),
        ]);
    }

    public function testBroadcastSubscriptions(): void
    {
        $this->subscribe();
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createPost(title: "Foobar") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $broadcastDriverManager = $this->app->make(BroadcastDriverManager::class);

        $logDriver = $broadcastDriverManager->driver();
        $this->assertInstanceOf(LogBroadcaster::class, $logDriver);

        $broadcasts = $logDriver->broadcasts();

        $this->assertNotNull($broadcasts);
        /** @var array<mixed> $broadcasts */
        $this->assertCount(1, $broadcasts);

        $broadcasted = Arr::get(Arr::first($broadcasts), 'data', []);
        $this->assertArrayHasKey('onPostCreated', $broadcasted);
        $this->assertSame(['title' => 'Foobar'], $broadcasted['onPostCreated']);
    }

    public function testWithFieldAlias(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription {
            alias: onPostCreated {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $cache = $this->app->make(CacheStorageManager::class);

        $subscriber = $cache
            ->subscribersByTopic('ON_POST_CREATED')
            ->first();
        $this->assertNotNull($subscriber);

        $response->assertExactJson([
            'data' => [
                'alias' => null,
            ],
            'extensions' => [
                'lighthouse_subscriptions' => [
                    'channel' => $subscriber->channel,
                ],
            ],
        ]);
    }

    public function testWithoutExcludeEmpty(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.subscriptions.exclude_empty', false);

        $this->subscribe();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => '42',
            ],
            'extensions' => [
                'lighthouse_subscriptions' => [
                    'channel' => null,
                ],
            ],
        ]);
    }

    public function testBroadcastsSubscriptionWithEnumArgumentLiteral(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription {
            onPostUpdated(filter: { statuses: [DELETED] }) {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->updatePost();

        $response->assertGraphQLBroadcasted([
            ['title' => 'Foobar'],
        ]);
    }

    public function testBroadcastsSubscriptionWithEnumArgumentVariable(): void
    {
        $response = $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription ($filter: PostFilter!) {
            onPostUpdated(filter: $filter) {
                title
            }
        }
        GRAPHQL, [
            'filter' => [
                'statuses' => ['DELETED'],
            ],
        ])->assertGraphQLErrorFree();

        $this->updatePost();

        $response->assertGraphQLBroadcasted([
            ['title' => 'Foobar'],
        ]);
    }

    public function testStoresEnumVariableByNameWhenInternalValueIsAnotherName(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        enum Role {
            USER @enum(value: "ADMIN")
            ADMIN @enum(value: "superuser")
        }

        extend type Subscription {
            onRoleChanged(role: Role!): Post
                @subscription(class: "Tests\\Utils\\Subscriptions\\OnPostCreated")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription ($role: Role!) {
            onRoleChanged(role: $role) {
                title
            }
        }
        GRAPHQL, [
            'role' => 'USER',
        ])->assertGraphQLErrorFree();

        $cache = $this->app->make(CacheStorageManager::class);
        $subscriber = $cache->subscribersByTopic('ON_ROLE_CHANGED')->first();
        $this->assertInstanceOf(Subscriber::class, $subscriber);

        $this->assertSame(['role' => 'ADMIN'], $subscriber->args);
        $this->assertSame(['role' => 'USER'], $subscriber->variables);
    }

    public function testStoresInputObjectVariableAsProvidedByTheClient(): void
    {
        $typeRegistry = $this->app->make(TypeRegistry::class);
        $typeRegistry->register(new InputObjectType([
            'name' => 'PostSearch',
            'fields' => [
                'titles' => Type::listOf(Type::string()),
            ],
            'parseValue' => static fn (array $fields): array => ['titles' => implode(',', $fields['titles'])],
        ]));

        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        extend type Subscription {
            onPostSearched(search: PostSearch!): Post
                @subscription(class: "Tests\\Utils\\Subscriptions\\OnPostCreated")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription ($search: PostSearch!) {
            onPostSearched(search: $search) {
                title
            }
        }
        GRAPHQL, [
            'search' => [
                'titles' => ['Foo', 'Bar'],
            ],
        ])->assertGraphQLErrorFree();

        $cache = $this->app->make(CacheStorageManager::class);
        $subscriber = $cache->subscribersByTopic('ON_POST_SEARCHED')->first();
        $this->assertInstanceOf(Subscriber::class, $subscriber);

        $this->assertSame(
            ['search' => ['titles' => ['Foo', 'Bar']]],
            $subscriber->variables,
        );
    }

    public function testStoresOnlyVariablesTheOperationDeclares(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription ($filter: PostFilter!) {
            onPostUpdated(filter: $filter) {
                title
            }
        }
        GRAPHQL, [
            'filter' => [
                'statuses' => ['DELETED'],
            ],
            'undeclared' => 'ignored',
        ])->assertGraphQLErrorFree();

        $cache = $this->app->make(CacheStorageManager::class);
        $subscriber = $cache->subscribersByTopic('ON_POST_UPDATED')->first();
        $this->assertInstanceOf(Subscriber::class, $subscriber);

        $this->assertSame(
            ['filter' => ['statuses' => ['DELETED']]],
            $subscriber->variables,
        );
    }

    public function testStoresNullEnumListVariable(): void
    {
        $this->schema .= /** @lang GraphQL */ <<<'GRAPHQL'
        extend type Subscription {
            onPostFiltered(statuses: [PostStatus!]): Post
                @subscription(class: "Tests\\Utils\\Subscriptions\\OnPostCreated")
        }
        GRAPHQL;

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription ($statuses: [PostStatus!]) {
            onPostFiltered(statuses: $statuses) {
                title
            }
        }
        GRAPHQL, [
            'statuses' => null,
        ])->assertGraphQLErrorFree();

        $cache = $this->app->make(CacheStorageManager::class);
        $subscriber = $cache->subscribersByTopic('ON_POST_FILTERED')->first();
        $this->assertInstanceOf(Subscriber::class, $subscriber);

        $this->assertSame(
            ['statuses' => null],
            $subscriber->variables,
        );
    }

    public function testWithExcludeEmpty(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.subscriptions.exclude_empty', true);

        $this->subscribe();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => '42',
            ],
        ]);
    }

    public function testWithGuard(): void
    {
        $this->be(new User());
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription OnPostCreated {
            onPostCreated {
                body
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $authFactory = $this->app->make(AuthFactory::class);
        $sessionGuard = $authFactory->guard();
        $this->assertInstanceOf(SessionGuard::class, $sessionGuard);
        $sessionGuard->logout();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createPost(title: "foo", body: "bar") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $broadcastDriverManager = $this->app->make(BroadcastDriverManager::class);

        $log = $broadcastDriverManager->driver();
        $this->assertInstanceOf(LogBroadcaster::class, $log);

        $broadcasts = $log->broadcasts();

        $this->assertIsArray($broadcasts);
        $this->assertCount(1, $broadcasts);

        $this->assertSame(
            [
                'onPostCreated' => [
                    'body' => 'bar',
                ],
            ],
            Arr::first($broadcasts)['data'] ?? null,
        );
    }

    public function testGraphQLSubscriptionAuthorized(): void
    {
        $response = $this->subscribe();
        $response->assertGraphQLSubscriptionAuthorized($this);
    }

    public function testGraphQLSubscriptionNotAuthorized(): void
    {
        $user = new User();
        $user->name = 'fail_the_authorize_of_subscription';
        $this->be($user);

        $response = $this->subscribe();
        $response->assertGraphQLSubscriptionNotAuthorized($this);
    }

    public function testGraphQLBroadcastedEvents(): void
    {
        $response = $this->subscribe();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createPost(title: "foo", body: "bar") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $response->assertGraphQLBroadcasted([
            ['title' => 'foo'],
        ]);
    }

    public function testGraphQLBroadcastedEventsTwice(): void
    {
        $response = $this->subscribe();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createPost(title: "foo", body: "bar") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            createPost(title: "baz", body: "boom") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();

        $response->assertGraphQLBroadcasted([
            ['title' => 'foo'],
            ['title' => 'baz'],
        ]);
    }

    public function testGraphQLNotBroadcastedEventsViaSpy(): void
    {
        $response = $this->subscribe();

        $mock = $response->graphQLSubscriptionMock();
        $this->assertInstanceOf(MockInterface::class, $mock); // @phpstan-ignore method.alreadyNarrowedType (aids IDE)
        $mock->shouldNotHaveReceived('broadcast');
    }

    public function testGraphQLNotBroadcasted(): void
    {
        $response = $this->subscribe();

        $response->assertGraphQLNotBroadcasted();
    }

    public function testGraphQLChannelName(): void
    {
        $response = $this->subscribe();

        $this->assertSame($response->graphQLSubscriptionChannelName(), $response->json('extensions.lighthouse_subscriptions.channel'));
    }

    private function subscribe(): TestResponse
    {
        return $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        subscription OnPostCreated {
            onPostCreated {
                title
            }
        }
        GRAPHQL);
    }

    private function updatePost(): void
    {
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        mutation {
            updatePost(title: "Foobar") {
                title
            }
        }
        GRAPHQL)->assertGraphQLErrorFree();
    }

    /**
     * Build the expectation for the first subscription response.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildResponse(string $fieldName, string $channel): array
    {
        return [
            'data' => [
                $fieldName => null,
            ],
            'extensions' => [
                'lighthouse_subscriptions' => [
                    'channel' => $channel,
                ],
            ],
        ];
    }
}
