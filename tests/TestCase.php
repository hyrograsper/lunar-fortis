<?php

declare(strict_types=1);

namespace Hyrograsper\LunarFortis\Tests;

use Hyrograsper\LunarFortis\LunarFortisServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;
use Override;

use function Orchestra\Testbench\default_migration_path;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    #[Override]
    protected function getPackageProviders($app): array
    {
        return [LunarFortisServiceProvider::class];
    }

    /**
     * Discover vendor providers the way an application does, so Lunar boots with
     * every provider it relies on (nested sets, media, permissions, ...).
     *
     * @return list<string>
     */
    #[Override]
    public function ignorePackageDiscoveriesFrom(): array
    {
        return [];
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->app->make('migrator')->path(default_migration_path());
    }

    #[Override]
    protected function defineEnvironment($app): void
    {
        $connection = getenv('DB_CONNECTION');

        $app['config']->set('database.default', is_string($connection) && $connection !== '' ? $connection : 'testing');
        $app['config']->set('fortis', fortisTestConfig());
        $app['config']->set('cache.default', 'array');
        $app['config']->set('scout.driver', 'null');
    }
}
