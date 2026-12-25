<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Providers\TenantServiceProvider;
use OakStack\Tenancy\Provisioner;
use OakStack\Tenancy\TenantDatabase;
use OakStack\Tenancy\TenantManager;
use Orchestra\Testbench\TestCase as Testbench;

require_once __DIR__.'/fixtures/models.php';
require_once __DIR__.'/fixtures/jobs.php';

/**
 * An application on app.test with the tenants acme and globex. The central database has a notes table
 * too, with a row that says CENTRAL: whatever falls back to the wrong database is seen at once.
 */
abstract class TestCase extends Testbench
{
    protected static string $directory;

    protected Tenant $acme;

    protected Tenant $globex;

    protected function getPackageProviders($app): array
    {
        return [TenantServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        self::$directory = sys_get_temp_dir().'/tenancy_'.getmypid();
        File::ensureDirectoryExists(self::$directory);
        self::environment($app, self::$directory);
    }

    public static function environment($app, string $directory): void
    {
        $server = getenv('TEST_DB') ?: 'sqlite';

        $app['config']->set([
            'app.url' => 'http://app.test',
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'auth.providers.users.model' => User::class,
            'cache.default' => 'array',
            'cache.stores.file.path' => "$directory/cache",
            'cache.stores.database.connection' => null,
            'database.default' => $server,
            'database.redis.client' => 'predis',
            'database.redis.cache.port' => getenv('REDIS_PORT') ?: 6379,
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            'queue.failed.database' => null,
            'session.driver' => 'database',
            'tenancy.central_domain' => 'app.test',
            'tenancy.migrations' => __DIR__.'/fixtures/tenant_migrations',
            'tenancy.sqlite_directory' => "$directory/tenants",
        ]);

        if ($server === 'sqlite') {
            touch("$directory/central.sqlite");
            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite', 'database' => "$directory/central.sqlite", 'prefix' => '',
                'foreign_key_constraints' => true, 'busy_timeout' => 10000,
            ]);
        } else {
            foreach (['host', 'port', 'database', 'username', 'password'] as $key) {
                $app['config']->set("database.connections.$server.$key", getenv('DB_'.strtoupper($key)) ?: '');
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('text');
        });
        DB::table('notes')->insert(['text' => 'CENTRAL']);
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('number');
        });
        Artisan::call('migrate', ['--force' => true]);

        // cache, jobs and sessions as a new Laravel application has them
        foreach (['create_cache_table', 'create_jobs_table'] as $migration) {
            (require glob(base_path("migrations/*$migration.php"))[0])->up();
        }
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });

        $this->acme = $this->tenant('acme');
        $this->globex = $this->tenant('globex');
    }

    protected function tearDown(): void
    {
        $this->tenancy()->leave();

        if (Schema::hasTable('tenants')) {
            Tenant::all()->each(fn ($tenant) => $this->app->make(TenantDatabase::class)->drop($tenant));
        }

        File::deleteDirectory(self::$directory);
        parent::tearDown();
    }

    protected function tenancy(): TenantManager
    {
        return $this->app->make(TenantManager::class);
    }

    protected function tenant(string $subdomain, ?User $owner = null): Tenant
    {
        return $this->app->make(Provisioner::class)->create(['name' => ucfirst($subdomain), 'subdomain' => $subdomain], $owner);
    }

    protected function note(Tenant $tenant, string $text): Note
    {
        return $tenant->run(fn () => Note::create(['text' => $text]));
    }

    protected function notesOf(Tenant $tenant): array
    {
        return $tenant->run(fn () => Note::orderBy('id')->pluck('text')->all());
    }

    /** What the central database has besides its own row. */
    protected function strayNotes(): array
    {
        return $this->tenancy()->central(fn () => DB::table('notes')->where('text', '!=', 'CENTRAL')->pluck('text')->all());
    }
}
