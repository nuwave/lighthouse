<?php declare(strict_types=1);

namespace Tests\Integration;

use GraphQL\Error\Error;
use GraphQL\Language\Parser;
use GraphQL\Utils\AST;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Nuwave\Lighthouse\GraphQL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Utils\Queries\Foo;

final class QueryCacheTest extends TestCase
{
    public function testEnabledWithDefaults(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.validation_cache.enable', false);

        $event = Event::fake();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $event->assertDispatchedTimes(CacheMissed::class, 1);
        $event->assertDispatchedTimes(CacheHit::class, 0);
        $event->assertDispatchedTimes(KeyWritten::class, 1);

        // second request should be hit
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $event->assertDispatchedTimes(CacheMissed::class, 1);
        $event->assertDispatchedTimes(CacheHit::class, 1);
        $event->assertDispatchedTimes(KeyWritten::class, 1);
    }

    public function testStoreModeWithRestrictedSerializableClasses(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'store');
        $config->set('lighthouse.validation_cache.enable', false);

        // An empty allowlist turns every unserialized object into __PHP_Incomplete_Class
        $config->set('cache.stores.array.serialize', true);
        $config->set('cache.serializable_classes', []);

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $event = Event::fake(KeyWritten::class);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $event->assertDispatchedTimes(KeyWritten::class, 1);
    }

    public function testDifferentQueriesHasDifferentKeys(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.validation_cache.enable', false);

        $event = Event::fake();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $event->assertDispatchedTimes(CacheMissed::class, 2);
        $event->assertDispatchedTimes(CacheHit::class, 0);
        $event->assertDispatchedTimes(KeyWritten::class, 2);
    }

    public function testDisabled(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', false);
        $config->set('lighthouse.validation_cache.enable', false);

        $event = Event::fake();

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $event->assertDispatchedTimes(CacheMissed::class, 0);
        $event->assertDispatchedTimes(CacheHit::class, 0);
        $event->assertDispatchedTimes(KeyWritten::class, 0);
    }

    public function testModeOPcache(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'opcache');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $expectedFilePath = 'lighthouse-query-v3-ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0.php';
        $filesystem->assertMissing($expectedFilePath);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);
        $filesystem->assertExists($expectedFilePath);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);
        $filesystem->assertExists($expectedFilePath);
    }

    /** @dataProvider modes */
    #[DataProvider('modes')]
    public function testValidationErrorsFromCachedQueryHaveLocations(string $mode): void
    {
        $this->skipUnlessFromArrayRestoresSource();

        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', $mode);
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        query ($unused: Int) {
            foo
        }
        GRAPHQL;

        $expectedLocations = [
            [
                'line' => 1,
                'column' => 8,
            ],
        ];

        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
    }

    /** @dataProvider modes */
    #[DataProvider('modes')]
    public function testExecutionErrorsFromCachedQueryHaveLocations(string $mode): void
    {
        $this->skipUnlessFromArrayRestoresSource();

        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', $mode);
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $this->mockResolver(static fn () => throw new Error('foo'));

        $this->schema = /** @lang GraphQL */ <<<'GRAPHQL'
        type Query {
            foo: Int @mock
        }
        GRAPHQL;

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;

        $expectedLocations = [
            [
                'line' => 2,
                'column' => 5,
            ],
        ];

        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
    }

    /** @dataProvider modes */
    #[DataProvider('modes')]
    public function testErrorsFromPersistedQueryHaveLocations(string $mode): void
    {
        $this->skipUnlessFromArrayRestoresSource();

        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', $mode);
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));
        $config->set('lighthouse.persisted_queries', true);

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        query ($unused: Int) {
            foo
        }
        GRAPHQL;

        $extensions = [
            'persistedQuery' => [
                'version' => 1,
                'sha256Hash' => hash('sha256', $query),
            ],
        ];

        $expectedLocations = [
            [
                'line' => 1,
                'column' => 8,
            ],
        ];

        $this->postGraphQL([
            'query' => $query,
            'extensions' => $extensions,
        ])->assertJsonPath('errors.0.locations', $expectedLocations);
        $this->postGraphQL([
            'extensions' => $extensions,
        ])->assertJsonPath('errors.0.locations', $expectedLocations);
    }

    public function testErrorsFromStoreInHybridModeHaveLocations(): void
    {
        $this->skipUnlessFromArrayRestoresSource();

        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        query ($unused: Int) {
            foo
        }
        GRAPHQL;
        $queryHash = hash('sha256', $query);

        Cache::put(key: "lighthouse:query:v3:{$queryHash}", value: [
            'ast' => Parser::parse($query)->toArray(),
            'query' => $query,
        ]);

        $expectedLocations = [
            [
                'line' => 1,
                'column' => 8,
            ],
        ];

        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
        $filesystem->assertExists("lighthouse-query-v3-{$queryHash}.php");
        $this->graphQL($query)->assertJsonPath('errors.0.locations', $expectedLocations);
    }

    /** @dataProvider opcacheModes */
    #[DataProvider('opcacheModes')]
    public function testRebuildsFileWithoutQuery(string $mode): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', $mode);
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;
        $fileName = 'lighthouse-query-v3-' . hash('sha256', $query) . '.php';

        $astArray = Parser::parse($query)->toArray();
        $filesystem->put($fileName, '<?php return ' . var_export($astArray, true) . ';');

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->assertSame($query, (require $filesystem->path($fileName))['query']);
    }

    /** @dataProvider opcacheModes */
    #[DataProvider('opcacheModes')]
    public function testRejectsHashThatIsNotSha256(string $mode): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', $mode);
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $filesystem->makeDirectory('lighthouse-query-v3-');
        $filesystem->put('victim.php', '<?php return "not an array";');

        $graphQL = $this->app->make(GraphQL::class);

        try {
            $graphQL->parse(query: '{ foo }', hash: '/../victim');
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $invalidArgumentException) {
            $this->assertSame('Expected the query hash to be 64 lowercase hex characters, got: /../victim.', $invalidArgumentException->getMessage());
        }

        $filesystem->assertExists('victim.php');
    }

    /** @return iterable<array{string}> */
    public static function opcacheModes(): iterable
    {
        yield ['opcache'];
        yield ['hybrid'];
    }

    public function testModeHybrid(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $event = Event::fake();

        $expectedFilePath = 'lighthouse-query-v3-ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0.php';
        $filesystem->assertMissing($expectedFilePath);

        // First request should miss both caches and create both store and file cache
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $filesystem->assertExists($expectedFilePath);
        $event->assertDispatchedTimes(CacheMissed::class, 1);
        $event->assertDispatchedTimes(CacheHit::class, 0);
        $event->assertDispatchedTimes(KeyWritten::class, 1);

        // Second request should hit file cache (no store cache events)
        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $filesystem->assertExists($expectedFilePath);
        // No additional cache events since file cache is used directly
        $event->assertDispatchedTimes(CacheMissed::class, 1);
        $event->assertDispatchedTimes(CacheHit::class, 0);
        $event->assertDispatchedTimes(KeyWritten::class, 1);
    }

    public function testModeHybridWithPopulatedCacheStoreButMissingFile(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;
        $queryHash = 'ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0';

        $expectedFilePath = "lighthouse-query-v3-{$queryHash}.php";
        $filesystem->assertMissing($expectedFilePath);

        $queryInstance = Parser::parse($query);

        Cache::put(
            key: "lighthouse:query:v3:{$queryHash}",
            value: [
                'ast' => $queryInstance->toArray(),
                'query' => $query,
            ],
        );

        $event = Event::fake();

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $filesystem->assertExists($expectedFilePath);
        $event->assertDispatchedTimes(CacheMissed::class, 0);
        $event->assertDispatchedTimes(CacheHit::class, 1);
        $event->assertDispatchedTimes(KeyWritten::class, 0);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $filesystem->assertExists($expectedFilePath);
        $event->assertDispatchedTimes(CacheMissed::class, 0);
        $event->assertDispatchedTimes(CacheHit::class, 1);
        $event->assertDispatchedTimes(KeyWritten::class, 0);
    }

    public function testRebuildsInvalidFile(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'opcache');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $fileName = 'lighthouse-query-v3-ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0.php';
        $filesystem->put($fileName, '');

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->assertIsArray(require $filesystem->path($fileName));
    }

    public function testRebuildsTruncatedFile(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'opcache');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $fileName = 'lighthouse-query-v3-ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0.php';
        $filesystem->put($fileName, "<?php return array (\n  'kind' => 'Document',");

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->assertIsArray(require $filesystem->path($fileName));
    }

    public function testRebuildsInvalidFileFromInvalidStoreInHybridMode(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $queryHash = 'ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0';
        $fileName = "lighthouse-query-v3-{$queryHash}.php";
        $filesystem->put($fileName, '');
        Cache::put(key: "lighthouse:query:v3:{$queryHash}", value: '');

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->assertIsArray(require $filesystem->path($fileName));
        $this->assertIsArray(Cache::get("lighthouse:query:v3:{$queryHash}"));
    }

    public function testNeverRunsCodeFromStoreInHybridMode(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $queryHash = 'ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0';
        $fileName = "lighthouse-query-v3-{$queryHash}.php";
        $plantedCode = '<?php throw new \\Exception("Code from the cache store ran.");';
        Cache::put(key: "lighthouse:query:{$queryHash}", value: $plantedCode);
        Cache::put(key: "lighthouse:query:v3:{$queryHash}", value: $plantedCode);

        $this->graphQL(/** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $contents = $filesystem->get($fileName);
        $this->assertIsString($contents);
        $this->assertStringNotContainsString($plantedCode, $contents);
        $this->assertIsArray(require $filesystem->path($fileName));
    }

    public function testNeverWritesObjectsFromStoreInHybridMode(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;
        $queryHash = 'ec859ac754fc185143d0daf8dcfa644b5e2271e219b9a8f80c3a6fdfb0ce67d0';
        $astArray = Parser::parse($query)->toArray();
        $astArray['definitions'][0]['selectionSet']['selections'][0]['planted'] = new \ArrayObject();
        Cache::put(key: "lighthouse:query:v3:{$queryHash}", value: [
            'ast' => $astArray,
            'query' => $query,
        ]);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $contents = $filesystem->get("lighthouse-query-v3-{$queryHash}.php");
        $this->assertIsString($contents);
        $this->assertStringNotContainsString('__set_state', $contents);
    }

    public function testKeepsQueryWhenHybridModeWritesFileFromStore(): void
    {
        $filesystem = Storage::fake();

        $config = $this->app->make(ConfigRepository::class);
        $config->set('lighthouse.query_cache.enable', true);
        $config->set('lighthouse.query_cache.mode', 'hybrid');
        $config->set('lighthouse.query_cache.opcache_path', $filesystem->path(''));

        $query = /** @lang GraphQL */ <<<'GRAPHQL'
        {
            foo
        }
        GRAPHQL;
        $queryHash = hash('sha256', $query);

        Cache::put(key: "lighthouse:query:v3:{$queryHash}", value: [
            'ast' => Parser::parse($query)->toArray(),
            'query' => $query,
        ]);

        $this->graphQL($query)->assertExactJson([
            'data' => [
                'foo' => Foo::THE_ANSWER,
            ],
        ]);

        $this->assertSame($query, (require $filesystem->path("lighthouse-query-v3-{$queryHash}.php"))['query']);
    }

    /** @return iterable<array{string}> */
    public static function modes(): iterable
    {
        yield ['store'];
        yield ['opcache'];
        yield ['hybrid'];
    }

    private function skipUnlessFromArrayRestoresSource(): void
    {
        // TODO remove after requiring webonyx/graphql-php with the source parameter of AST::fromArray()
        if ((new \ReflectionMethod(AST::class, 'fromArray'))->getNumberOfParameters() < 2) {
            $this->markTestSkipped('Requires webonyx/graphql-php that restores the source in AST::fromArray().');
        }
    }
}
