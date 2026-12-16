<?php declare(strict_types=1);

namespace Benchmarks;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Application;
use Illuminate\Testing\AssertableJsonString;
use Tally\Meter;
use Tally\ScratchDirectory;
use Tests\DBTestCase;

use function Safe\json_encode;

abstract class GraphQLBench
{
    protected BenchmarkTestCase $testCase;

    public function __construct(
        protected Meter $meter,
        protected ScratchDirectory $scratchDirectory,
    ) {}

    protected function bootApplication(string $schema): void
    {
        $this->testCase = new BenchmarkTestCase('benchmark');
        $this->testCase->setSchema($schema);
        $this->testCase->setUp();

        // Like Redis or Memcached, which serialize what they store
        $this->config()->set('cache.stores.array.serialize', true);
        $this->app()->make(CacheManager::class)->forgetDriver('array');
    }

    protected function useSQLiteInMemory(): void
    {
        $config = $this->config();
        // The User test model pins this connection name
        $config->set('database.default', DBTestCase::DEFAULT_CONNECTION);
        $config->set('database.connections.' . DBTestCase::DEFAULT_CONNECTION, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $this->testCase->artisan('migrate', [
            '--path' => __DIR__ . '/../../tests/database/migrations',
            '--realpath' => true,
        ]);
    }

    /**
     * Sends the query, then fails on GraphQL errors without counting the check.
     *
     * @param  array<string, mixed>  $variables
     * @param  (\Closure(AssertableJsonString): mixed)|null  $assertResponse
     */
    protected function graphQL(string $query, array $variables = [], ?\Closure $assertResponse = null): void
    {
        $content = $this->testCase->graphQL($query, $variables)->getContent();
        // Decoded only within the closure, so the counted code does not free it
        $this->meter->exclude(static function () use ($content, $assertResponse): void {
            $json = new AssertableJsonString((string) $content);

            $errors = $json->json('errors');
            if ($errors !== null) {
                $encodedErrors = json_encode($errors);
                throw new \RuntimeException("Expected the GraphQL response to contain no errors, got: {$encodedErrors}.");
            }

            if ($assertResponse instanceof \Closure) {
                $assertResponse($json);
            }
        });
    }

    protected function app(): Application
    {
        return $this->testCase->app();
    }

    protected function config(): ConfigRepository
    {
        return $this->app()->make(ConfigRepository::class);
    }
}
