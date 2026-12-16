<?php declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Mattiasgeniar\PhpunitQueryCountAssertions\AssertsQueryCounts;

abstract class DBTestCase extends TestCase
{
    use AssertsQueryCounts;

    public const DEFAULT_CONNECTION = 'mysql';

    public const ALTERNATE_CONNECTION = 'alternate';

    /** Indicates if migrations ran. */
    protected static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! static::$migrated) {
            $this->artisan('migrate:fresh', [
                '--path' => __DIR__ . '/database/migrations',
                '--realpath' => true,
            ]);

            static::$migrated = true;
        }

        // Ensure we start from a clean slate each time
        // We cannot use transactions, as they do not reset autoincrement
        foreach ($this->tableNames() as $tableName) {
            DB::table($tableName)->truncate();
        }

        $this->withFactories(__DIR__ . '/database/factories');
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

    /** @return array<string> */
    protected function tableNames(): array
    {
        return array_column(
            match (DB::getDriverName()) {
                'pgsql' => DB::select('SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema()'),
                default => DB::select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = database()'),
            },
            'name',
        );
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
