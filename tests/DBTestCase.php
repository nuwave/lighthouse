<?php declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mattiasgeniar\PhpunitQueryCountAssertions\AssertsQueryCounts;

abstract class DBTestCase extends TestCase
{
    use AssertsQueryCounts;
    use RefreshDatabase;

    public const DEFAULT_CONNECTION = 'mysql';

    public const ALTERNATE_CONNECTION = 'alternate';

    /** @var array<int, string> */
    protected array $connectionsToTransact = [
        self::DEFAULT_CONNECTION,
        self::ALTERNATE_CONNECTION,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withFactories(__DIR__ . '/database/factories');
    }

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return [
            '--path' => __DIR__ . '/database/migrations',
            '--realpath' => true,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $config = $app->make(ConfigRepository::class);
        $config->set('database.default', self::DEFAULT_CONNECTION);
        $config->set('database.connections.' . self::DEFAULT_CONNECTION, $this->connectionOptions());
        $config->set('database.connections.' . self::ALTERNATE_CONNECTION, $this->connectionOptions());
    }

    protected static function withoutIdentifierQuotes(string $sql): string
    {
        return str_replace(['`', '"'], '', $sql);
    }

    /** @return array<string, mixed> */
    protected function connectionOptions(): array
    {
        return [
            'driver' => env('LIGHTHOUSE_TEST_DB_DRIVER', 'mysql'),
            'database' => env('LIGHTHOUSE_TEST_DB_DATABASE', 'test'),
            'username' => env('LIGHTHOUSE_TEST_DB_USERNAME', 'root'),
            'password' => env('LIGHTHOUSE_TEST_DB_PASSWORD', ''),
            'host' => env('LIGHTHOUSE_TEST_DB_HOST', 'mysql'),
            'port' => env('LIGHTHOUSE_TEST_DB_PORT', '3306'),
            'unix_socket' => env('LIGHTHOUSE_TEST_DB_UNIX_SOCKET', null),
        ];
    }
}
