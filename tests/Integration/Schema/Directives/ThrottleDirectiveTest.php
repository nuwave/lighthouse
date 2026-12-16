<?php declare(strict_types=1);

namespace Tests\Integration\Schema\Directives;

use Carbon\Carbon;
use Faker\Factory;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Response;
use Nuwave\Lighthouse\Exceptions\DefinitionException;
use Nuwave\Lighthouse\Exceptions\RateLimitException;
use Tests\TestCase;
use Tests\Utils\Queries\Foo;

final class ThrottleDirectiveTest extends TestCase
{
    public function testWrongLimiterName(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(name: "test")
        }
        GRAPHQL;

        $this->expectException(DefinitionException::class);
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL);
    }

    public function testNamedLimiterReturnsRequest(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(name: "test")
        }
        GRAPHQL;

        $rateLimiter = $this->app->make(RateLimiter::class);
        $rateLimiter->for(
            'test',
            static fn (): Response => response('Custom response...', 429),
        );

        $this->expectException(DefinitionException::class);
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL);
    }

    public function testNamedLimiter(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(name: "test")
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $rateLimiter = $this->app->make(RateLimiter::class);
        $rateLimiter->for(
            'test',
            static fn (): Limit => Limit::perMinute(1),
        );

        $this->graphQL($query)->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->graphQL($query)->assertGraphQLError(
            new RateLimitException('Query.foo', 60),
        );
    }

    public function testLimitClears(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(name: "test")
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $rateLimiter = $this->app->make(RateLimiter::class);
        $rateLimiter->for(
            'test',
            static fn (): Limit => Limit::perMinute(1),
        );

        $knownDate = Carbon::createStrict(2020, 1, 1, 1); // arbitrary known date
        $this->travelTo($knownDate);

        $this->graphQL($query)->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->graphQL($query)->assertGraphQLError(
            new RateLimitException('Query.foo', 60),
        );

        // wait two minutes and assert that the limit is reset
        $this->travel(2)->minutes();

        $this->graphQL($query)->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);
    }

    public function testNamedLimiterProvidesRetryAfter(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(name: "test")
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $rateLimiter = $this->app->make(RateLimiter::class);
        $rateLimiter->for(
            'test',
            static fn (): Limit => Limit::perMinute(1),
        );

        $knownDate = Carbon::createStrict(2020, 1, 1, 1); // arbitrary known date
        $this->travelTo($knownDate);

        $this->graphQL($query)->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->travel(20)->seconds();

        $this->graphQL($query)->assertJson([
            'errors' => [
                [
                    'message' => (new RateLimitException('Query.foo', 60))->getMessage(),
                    'extensions' => [
                        RateLimitException::RETRY_AFTER => 40,
                    ],
                ],
            ],
        ]);
    }

    public function testInlineLimiterProvidesRetryAfter(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(maxAttempts: 1, decayMinutes: 0.5)
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $knownDate = Carbon::createStrict(2020, 1, 1, 1); // arbitrary known date
        $this->travelTo($knownDate);

        $this->graphQL($query)->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->travel(10)->seconds();

        $this->graphQL($query)->assertJson([
            'errors' => [
                [
                    'message' => (new RateLimitException('Query.foo', 60))->getMessage(),
                    'extensions' => [
                        RateLimitException::RETRY_AFTER => 20,
                    ],
                ],
            ],
        ]);
    }

    public function testInlineLimiter(): void
    {
        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @throttle(maxAttempts: 1)
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $faker = Factory::create()->unique();
        $ip = $faker->ipv4;
        $ip2 = $faker->ipv4;

        $this->graphQL(query: $query, headers: ['REMOTE_ADDR' => $ip])->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->graphQL(query: $query, headers: ['REMOTE_ADDR' => $ip])->assertGraphQLError(
            new RateLimitException('Query.foo', 60),
        );

        $this->graphQL(query: $query, headers: ['REMOTE_ADDR' => $ip2])->assertJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);
    }
}
