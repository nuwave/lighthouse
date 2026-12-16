<?php declare(strict_types=1);

namespace Benchmarks;

use Nuwave\Lighthouse\Cache\QueryCache;
use Tally\Attribute\Before;
use Tally\Attribute\DataProvider;
use Tally\Attribute\ExpectedFor;
use Tally\Attribute\Warmup;
use Tests\TestCase;

#[Warmup(1)]
final class QueryCacheBench extends GraphQLBench
{
    private const FRAGMENTS = 100;

    private string $query;

    private string $opcachePath;

    /** @return iterable<string, array{string|null, bool}> */
    public static function provideCacheConfiguration(): iterable
    {
        yield 'no cache' => [null, false];
        yield 'validation cache' => [null, true];
        yield 'store' => ['store', false];
        yield 'store + validation cache' => ['store', true];
        yield 'opcache + validation cache' => ['opcache', true];
        yield 'hybrid + validation cache' => ['hybrid', true];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideHybridCacheConfiguration(): iterable
    {
        yield 'hybrid + validation cache' => ['hybrid', true];
    }

    #[Before]
    public function fillCaches(?string $queryCacheMode, bool $validationCache): void
    {
        $this->bootApplication(TestCase::PLACEHOLDER_QUERY);

        $config = $this->config();
        $config->set('lighthouse.query_cache.enable', $queryCacheMode !== null);
        $config->set('lighthouse.query_cache.mode', $queryCacheMode ?? 'store');
        // Tally shares the scratch directory between its two processes, but not the store
        $this->opcachePath = "{$this->scratchDirectory->path()}/" . getmypid();
        mkdir($this->opcachePath);
        $config->set('lighthouse.query_cache.opcache_path', $this->opcachePath);
        $config->set('lighthouse.validation_cache.enable', $validationCache);

        $fragmentNumbers = range(1, self::FRAGMENTS);
        $spreads = array_map(static fn (int $number): string => "...foo{$number}", $fragmentNumbers);
        $fragments = array_map(static fn (int $number): string => "fragment foo{$number} on Query { foo }", $fragmentNumbers);
        $this->query = implode("\n", ['{', ...$spreads, '}', ...$fragments]);

        $this->graphQL($this->query);
    }

    #[DataProvider('provideCacheConfiguration')]
    #[ExpectedFor('hybrid + validation cache', instructions: '25.98M', cycles: '31.93M', memory: '340.6KiB')]
    #[ExpectedFor('no cache', instructions: '186.9M', cycles: '224.6M', memory: '598.6KiB')]
    #[ExpectedFor('opcache + validation cache', instructions: '25.98M', cycles: '31.94M', memory: '340.6KiB')]
    #[ExpectedFor('store', instructions: '178.0M', cycles: '213.8M', memory: '845.5KiB')]
    #[ExpectedFor('store + validation cache', instructions: '29.48M', cycles: '35.93M', memory: '845.5KiB')]
    #[ExpectedFor('validation cache', instructions: '38.38M', cycles: '47.03M', memory: '597.8KiB')]
    public function benchQuery(?string $queryCacheMode, bool $validationCache): void
    {
        $this->graphQL($this->query);
    }

    /** Like a new server that misses the query the shared store already holds. */
    #[DataProvider('provideHybridCacheConfiguration')]
    #[ExpectedFor('hybrid + validation cache', instructions: '44.07M', cycles: '53.17M', memory: '1.842MiB')]
    public function benchQueryWithoutLocalFile(string $queryCacheMode, bool $validationCache): void
    {
        $this->meter->exclude($this->deleteLocalFiles(...));
        $this->graphQL($this->query);
    }

    private function deleteLocalFiles(): void
    {
        $localFiles = glob("{$this->opcachePath}/*.php");
        if ($localFiles === false || $localFiles === []) {
            throw new \RuntimeException("Expected the hybrid query cache to have written a local file to: {$this->opcachePath}.");
        }

        $this->app()->make(QueryCache::class)->clear(opcacheTTLHours: null, opcacheOnly: true);
        foreach ($localFiles as $localFile) {
            opcache_invalidate($localFile, force: true);
        }
    }
}
