<?php

namespace OakStack\Tenancy\Providers;

use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Factory as Queues;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Routing\Router;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OakStack\Tenancy\Cache\TenantCacheManager;
use OakStack\Tenancy\Commands;
use OakStack\Tenancy\JobsInTenants;
use OakStack\Tenancy\Later\TenantDeferredCallbacks;
use OakStack\Tenancy\Later\TenantDispatcher;
use OakStack\Tenancy\Middleware\IdentifyTenant;
use OakStack\Tenancy\Middleware\RequireMember;
use OakStack\Tenancy\TenantDatabase;
use OakStack\Tenancy\TenantManager;

class TenantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/tenancy.php', 'tenancy');

        $this->app->singleton(TenantManager::class, fn ($app) => new TenantManager($app->make(TenantDatabase::class), $this->central()));
        $this->app->singleton(TenantDatabase::class, fn ($app) => new TenantDatabase($app['db'], $app['config'], $this->central()));
        $this->app->singleton(JobsInTenants::class);

        $this->app->extend('cache', fn ($manager, $app) => new TenantCacheManager($app));
        $this->app->extend(Dispatcher::class, fn ($dispatcher, $app) => new TenantDispatcher(
            $app, fn ($connection = null) => $app->make(Queues::class)->connection($connection)
        ));
        $this->app->scoped(DeferredCallbackCollection::class, TenantDeferredCallbacks::class);
    }

    public function boot(Router $router): void
    {
        $this->app->make(TenantManager::class);   // now, while the default connection is still the central one
        $this->pinToCentral();

        $router->aliasMiddleware('tenant', IdentifyTenant::class);
        $router->aliasMiddleware('tenant.member', RequireMember::class);
        $this->callAfterResolving(Kernel::class, $this->sortMiddleware(...));

        Queue::createPayloadUsing(fn () => app(JobsInTenants::class)->payload());
        Event::listen(JobProcessing::class, [JobsInTenants::class, 'before']);
        Event::listen(JobAttempted::class, [JobsInTenants::class, 'after']);

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        if (config('tenancy.api.enabled')) {
            Route::prefix(config('tenancy.api.prefix'))->middleware(config('tenancy.api.middleware'))->group(__DIR__.'/../../routes/api.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([Commands\CreateTenant::class, Commands\MigrateTenants::class, Commands\SeedTenant::class, Commands\ListTenants::class]);
            $this->publishes([__DIR__.'/../../config/tenancy.php' => config_path('tenancy.php')], 'tenancy-config');
        }
    }

    private function central(): string
    {
        return config('database.default');
    }

    /**
     * The order in which a route lists its middleware must not matter. If "auth" or the model binding
     * ran before the tenant is known, they would look into the central database.
     */
    private function sortMiddleware(Kernel $kernel): void
    {
        $kernel->prependToMiddlewarePriority(IdentifyTenant::class);
        $kernel->addToMiddlewarePriorityAfter(AuthenticatesRequests::class, RequireMember::class);
    }

    /**
     * "null" as a connection means "the default one", which is another database while a tenant is
     * active. Jobs would be queued where no worker looks, and sessions would get lost.
     */
    private function pinToCentral(): void
    {
        $settings = ['queue.batching.database', 'queue.failed.database'];

        if (config('session.driver') === 'database') {
            $settings[] = 'session.connection';   // for the redis driver this is a Redis connection
        }

        foreach (['cache.stores', 'queue.connections'] as $group) {
            foreach (config($group, []) as $name => $config) {
                if (($config['driver'] ?? null) === 'database') {
                    $settings[] = "$group.$name.connection";
                }
            }
        }

        foreach (array_keys(config('auth.passwords', [])) as $broker) {
            $settings[] = "auth.passwords.$broker.connection";
        }

        foreach ($settings as $setting) {
            if (config($setting) === null) {
                config([$setting => $this->central()]);
            }
        }
    }
}
