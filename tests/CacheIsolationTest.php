<?php

namespace OakStack\Tenancy\Tests;

use BadMethodCallException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;

class CacheIsolationTest extends TestCase
{
    public static function stores(): array
    {
        return array_map(fn ($store) => [$store], ['array', 'file', 'database', ...(getenv('REDIS_PORT') ? ['redis'] : [])]);
    }

    private function useStore(string $store): void
    {
        config(['cache.default' => $store]);
        Cache::flush();
    }

    #[DataProvider('stores')]
    public function test_every_operation_stays_in_its_tenant(string $store): void
    {
        $this->useStore($store);
        Cache::put('key', 'central', 60);

        $this->acme->run(function () {
            $this->assertNull(Cache::get('key'));
            $this->assertTrue(Cache::add('key', 'acme', 60));
            $this->assertFalse(Cache::add('key', 'again', 60));
            Cache::putMany(['a' => 1, 'b' => 2], 60);
            Cache::forever('forever', 'acme');
            Cache::put('counter', 0, 60);
            Cache::increment('counter', 5);
            Cache::decrement('counter', 2);
            $this->assertEquals(['a' => 1, 'b' => 2, 'c' => null], Cache::many(['a', 'b', 'c']));
            $this->assertEquals(3, Cache::get('counter'));
        });

        $this->globex->run(function () {
            foreach (['key', 'a', 'b', 'forever', 'counter'] as $key) {
                $this->assertNull(Cache::get($key), $key);
            }
            Cache::forget('forever');
            $this->assertSame('globex', Cache::remember('key', 60, fn () => 'globex'));
        });

        $this->assertSame('central', Cache::get('key'));
        $this->assertNull(Cache::get('a'));
        $this->assertSame(['acme', 'acme'], $this->acme->run(fn () => [Cache::get('key'), Cache::get('forever')]));
    }

    #[DataProvider('stores')]
    public function test_locks_and_tags(string $store): void
    {
        $this->useStore($store);

        $this->acme->run(function () {
            $lock = Cache::lock('import', 60);
            $this->assertTrue($lock->get());
            $this->assertFalse(Cache::lock('import', 60)->get());
            $this->assertTrue($this->globex->run(fn () => Cache::lock('import', 60)->get()));
            $this->assertTrue(Cache::restoreLock('import', $lock->owner())->release());

            Cache::tags('reports')->put('june', 'acme', 60);
            $this->globex->run(function () {
                $this->assertNull(Cache::tags('reports')->get('june'));
                Cache::tags('reports')->put('june', 'globex', 60);
                Cache::tags('reports')->flush();
                $this->assertNull(Cache::tags('reports')->get('june'));
            });
            $this->assertSame('acme', Cache::tags('reports')->get('june'));
        });
    }

    /** Built once, used in every request of a long-running process. */
    public function test_objects_that_were_built_earlier_follow_the_tenant(): void
    {
        $repository = $this->app->make(Repository::class);
        $repository->put('key', 'central');

        $this->acme->run(function () use ($repository) {
            $this->assertNull($repository->get('key'));
            RateLimiter::hit('login:5');
        });

        $this->assertSame(0, $this->globex->run(fn () => RateLimiter::attempts('login:5')));
        $this->assertSame(1, $this->acme->run(fn () => RateLimiter::attempts('login:5')));
    }

    public function test_memo_and_failover_stores_are_separate_too(): void
    {
        config(['cache.stores.safe' => ['driver' => 'failover', 'stores' => ['array']]]);

        foreach (['memo' => fn () => Cache::memo(), 'safe' => fn () => Cache::store('safe')] as $name => $cache) {
            if ($name === 'memo' ? ! method_exists(Cache::getFacadeRoot(), 'memo') : ! class_exists('Illuminate\Cache\FailoverStore')) {
                continue;   // not in this version of Laravel
            }

            $this->acme->run(fn () => $cache()->put('key', $name, 60));

            $this->assertNull($this->globex->run(fn () => $cache()->get('key')), $name);
            $this->assertSame($name, $this->acme->run(fn () => $cache()->get('key')));
            $this->assertSame($name, $this->acme->run(fn () => Cache::get('key')));   // the store behind it
        }

        $this->assertNull(Cache::get('key'));
    }

    public function test_a_tenant_cannot_empty_the_cache_of_all(): void
    {
        $this->globex->run(fn () => Cache::put('key', 'globex', 60));

        foreach ([fn () => Cache::flush(), fn () => Cache::getStore()->all()] as $attempt) {
            try {
                $this->acme->run($attempt);
                $this->fail('It was allowed.');
            } catch (BadMethodCallException) {
                $this->assertSame('globex', $this->globex->run(fn () => Cache::get('key')));
            }
        }

        Cache::flush();
        $this->assertNull($this->globex->run(fn () => Cache::get('key')));
    }

    /** The session handler for Redis clones the store and gives the clone another connection. */
    public function test_a_cloned_store_is_independent(): void
    {
        $clone = clone Cache::store('redis');
        $clone->getStore()->setConnection('sessions');

        $this->assertSame('cache', Cache::store('redis')->getStore()->connection()->getName());
    }

    public function test_the_database_store_stays_in_the_central_database(): void
    {
        $this->useStore('database');
        $this->app->forgetInstance('cache.store');
        Cache::forgetDriver('database');

        $this->acme->run(fn () => Cache::put('key', 'acme', 60));   // first use, inside a tenant

        $this->assertDatabaseCount('cache', 1);
    }
}
