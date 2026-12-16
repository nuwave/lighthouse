<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema\AST;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use Nuwave\Lighthouse\Support\Utils;

use function Safe\ini_get;

/**
 * @phpstan-type CacheConfig array{
 *   enable: bool|int,
 *   path?: ?string,
 * }
 *
 * @phpstan-import-type SerializableDocumentAST from DocumentAST
 */
class ASTCache
{
    /**
     * Kept across Octane requests while OPcache is off, see https://github.com/nuwave/lighthouse/issues/2436.
     *
     * @var array<string, array{
     *     fingerprint: string,
     *     astArray: array<mixed>,
     * }>
     */
    protected static array $loadedCacheFiles = [];

    protected static ?bool $opcacheEnabled = null;

    protected bool $enable;

    protected string $path;

    public function __construct(
        ConfigRepository $config,
        protected Filesystem $filesystem,
    ) {
        /** @var CacheConfig $cacheConfig */
        $cacheConfig = $config->get('lighthouse.schema_cache');
        $this->enable = (bool) $cacheConfig['enable'];
        $this->path = $cacheConfig['path'] ?? base_path('bootstrap/cache/lighthouse-schema.php');
    }

    public function isEnabled(): bool
    {
        return $this->enable;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function set(DocumentAST $documentAST): void
    {
        $variable = var_export(
            value: $documentAST->toArray(),
            return: true,
        );
        $contents = /** @lang PHP */ "<?php return {$variable};";

        Utils::atomicPut(filesystem: $this->filesystem, path: $this->path(), contents: $contents);
        unset(static::$loadedCacheFiles[$this->path()]);
    }

    public function clear(): void
    {
        $this->filesystem->delete($this->path());
        unset(static::$loadedCacheFiles[$this->path()]);
    }

    /** @param  callable(): DocumentAST  $build */
    public function fromCacheOrBuild(callable $build): DocumentAST
    {
        $astArray = $this->load($this->path());
        if ($astArray !== null) {
            /** @var SerializableDocumentAST $astArray */

            return DocumentAST::fromArray($astArray);
        }

        $documentAST = $build();
        $this->set($documentAST);

        return $documentAST;
    }

    /** @return array<mixed>|null */
    protected function load(string $path): ?array
    {
        if ($this->opcacheEnabled()) {
            return Utils::requireArrayOrForget($this->filesystem, $path);
        }

        $fingerprint = $this->fingerprint($path);
        if ($fingerprint === null) {
            unset(static::$loadedCacheFiles[$path]);

            return null;
        }

        $loadedCacheFile = static::$loadedCacheFiles[$path] ?? null;
        if ($loadedCacheFile !== null && $loadedCacheFile['fingerprint'] === $fingerprint) {
            return $loadedCacheFile['astArray'];
        }

        $astArray = Utils::requireArrayOrForget($this->filesystem, $path);
        if ($astArray === null) {
            unset(static::$loadedCacheFiles[$path]);

            return null;
        }

        static::$loadedCacheFiles[$path] = [
            'fingerprint' => $fingerprint,
            'astArray' => $astArray,
        ];

        return $astArray;
    }

    protected function opcacheEnabled(): bool
    {
        return static::$opcacheEnabled
            ??= $this->computeOpcacheEnabled();
    }

    protected function computeOpcacheEnabled(): bool
    {
        if (! extension_loaded('Zend OPcache')) {
            return false;
        }

        $enabledForSAPI = PHP_SAPI !== 'cli'
            || filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOLEAN);

        return filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)
            && $enabledForSAPI;
    }

    /** Identifies a version of the cache file without reading it, null if it does not exist. */
    protected function fingerprint(string $path): ?string
    {
        clearstatcache(clear_realpath_cache: true, filename: $path);

        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }

        // Files are replaced atomically by moving a new file into place, which changes the inode
        return "{$stat['ino']}-{$stat['mtime']}-{$stat['size']}";
    }
}
