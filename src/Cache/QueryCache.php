<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Cache;

use GraphQL\Language\AST\DocumentNode;
use GraphQL\Utils\AST;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Filesystem\Filesystem;
use Nuwave\Lighthouse\Support\Utils;

use function Safe\preg_match;

class QueryCache
{
    protected bool $enable;

    protected string $mode;

    protected string $opcachePath;

    protected ?string $store;

    protected ?int $ttl;

    public function __construct(
        protected ConfigRepository $configRepository,
        protected Filesystem $filesystem,
    ) {
        $config = $this->configRepository->get('lighthouse.query_cache');

        $this->enable = (bool) $config['enable'];
        $this->mode = $config['mode'] ?? 'store';
        $this->opcachePath = rtrim($config['opcache_path'] ?? base_path('bootstrap/cache'), '/');
        $this->store = $config['store'] ?? null;
        $this->ttl = $config['ttl'] ?? null;
    }

    public function isEnabled(): bool
    {
        return $this->enable;
    }

    public function clear(?int $opcacheTTLHours, bool $opcacheOnly): void
    {
        if (in_array($this->mode, ['store', 'hybrid'], strict: true)
            && ! $opcacheOnly
        ) {
            $store = $this->makeCacheStore();
            $store->clear();
        }

        if (in_array($this->mode, ['opcache', 'hybrid'], strict: true)) {
            $files = $this->filesystem->glob($this->opcacheFilePathUnchecked('*'));

            if (is_int($opcacheTTLHours)) {
                $threshold = now()->subHours($opcacheTTLHours)->timestamp;
                $files = array_filter(
                    $files,
                    fn (string $file): bool => $this->filesystem->lastModified($file) < $threshold,
                );
            }

            $this->filesystem->delete($files);
        }
    }

    /** @param  \Closure(): DocumentNode  $parse */
    public function fromCacheOrParse(string $hash, \Closure $parse): DocumentNode
    {
        return match ($this->mode) {
            'store' => $this->fromStoreOrParse($hash, $parse),
            'opcache' => $this->fromOPcacheOrParse($hash, $parse),
            'hybrid' => $this->fromHybridOrParse($hash, $parse),
            default => throw new \InvalidArgumentException("Invalid query cache mode: {$this->mode}."),
        };
    }

    /** @param  \Closure(): DocumentNode  $parse */
    protected function fromStoreOrParse(string $hash, \Closure $parse): DocumentNode
    {
        $store = $this->makeCacheStore();
        // v2 holds arrays, which survive cache.serializable_classes
        // Old workers still read DocumentNode from v1
        $key = "lighthouse:query:v2:{$hash}";

        $astArray = $store->get(key: $key);
        if (is_array($astArray)) {
            $astInstance = AST::fromArray($astArray);
            assert($astInstance instanceof DocumentNode, 'The cached AST array is expected to convert to a DocumentNode.');

            return $astInstance;
        }

        $query = $parse();
        $store->put(key: $key, value: $query->toArray(), ttl: $this->ttl);

        return $query;
    }

    /** @param  \Closure(): DocumentNode  $parse */
    protected function fromOPcacheOrParse(string $hash, \Closure $parse): DocumentNode
    {
        $path = $this->opcacheFilePath($hash);

        $query = $this->requireOPcacheFile($path);
        if ($query !== null) {
            return $query;
        }

        $query = $parse();

        $contents = static::opcacheFileContents($query);
        Utils::atomicPut(filesystem: $this->filesystem, path: $path, contents: $contents);

        return $query;
    }

    /** @param  \Closure(): DocumentNode  $parse */
    protected function fromHybridOrParse(string $hash, \Closure $parse): DocumentNode
    {
        $path = $this->opcacheFilePath($hash);

        $query = $this->requireOPcacheFile($path);
        if ($query !== null) {
            return $query;
        }

        $store = $this->makeCacheStore();

        $contents = $store->get(key: "lighthouse:query:{$hash}");
        if (is_string($contents)) {
            Utils::atomicPut(filesystem: $this->filesystem, path: $path, contents: $contents);

            $query = $this->requireOPcacheFile($path);
            if ($query !== null) {
                return $query;
            }
        }

        $query = $parse();

        $contents = static::opcacheFileContents($query);
        $store->put(key: "lighthouse:query:{$hash}", value: $contents, ttl: $this->ttl);
        Utils::atomicPut(filesystem: $this->filesystem, path: $path, contents: $contents);

        return $query;
    }

    protected function makeCacheStore(): CacheRepository
    {
        $cacheFactory = Container::getInstance()->make(CacheFactory::class);

        return $cacheFactory->store($this->store);
    }

    public static function opcacheFileContents(DocumentNode $query): string
    {
        $queryArrayString = var_export(
            value: $query->toArray(),
            return: true,
        );

        return "<?php return {$queryArrayString};";
    }

    protected function requireOPcacheFile(string $path): ?DocumentNode
    {
        $astArray = Utils::requireArrayOrForget($this->filesystem, $path);
        if ($astArray === null) {
            return null;
        }

        $astInstance = AST::fromArray($astArray);
        assert($astInstance instanceof DocumentNode, 'The AST array is expected to convert to a DocumentNode.');

        return $astInstance;
    }

    public static function isSha256Hash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $hash) === 1;
    }

    protected function opcacheFilePath(string $hash): string
    {
        if (! static::isSha256Hash($hash)) {
            throw new \InvalidArgumentException("Expected the query hash to be 64 lowercase hex characters, got: {$hash}.");
        }

        return $this->opcacheFilePathUnchecked($hash);
    }

    protected function opcacheFilePathUnchecked(string $hashOrWildcard): string
    {
        return "{$this->opcachePath}/lighthouse-query-{$hashOrWildcard}.php";
    }
}
