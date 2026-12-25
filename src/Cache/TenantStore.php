<?php

namespace OakStack\Tenancy\Cache;

use BadMethodCallException;
use Illuminate\Cache\TaggableStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use OakStack\Tenancy\TenantManager;

/**
 * Adds the active tenant to every key at the moment it is used.
 *
 * Changing the prefix of the store when the tenant changes would not be enough: the rate limiter, a
 * controller or a singleton of the application may hold a store that was built earlier, and would go
 * on with the prefix of then. It also works for the file and array stores, which have no prefix.
 */
class TenantStore extends TaggableStore implements LockProvider
{
    /** What the framework asks of a particular store and what has nothing to do with keys. */
    private const HARMLESS = ['connection', 'getConnection', 'setConnection', 'lockConnection', 'setLockConnection', 'getRedis', 'getFilesystem', 'getDirectory'];

    public function __construct(private Store $store) {}

    public function get($key)
    {
        return $this->store->get($this->key($key));
    }

    public function many(array $keys)
    {
        $found = $this->store->many(array_map($this->key(...), $keys));

        return collect($keys)->mapWithKeys(fn ($key) => [$key => $found[$this->key($key)] ?? null])->all();
    }

    public function put($key, $value, $seconds)
    {
        return $this->store->put($this->key($key), $value, $seconds);
    }

    public function putMany(array $values, $seconds)
    {
        return $this->store->putMany(collect($values)->mapWithKeys(fn ($value, $key) => [$this->key($key) => $value])->all(), $seconds);
    }

    public function add($key, $value, $seconds)
    {
        return method_exists($this->store, 'add')
            ? $this->store->add($this->key($key), $value, $seconds)
            : $this->get($key) === null && $this->put($key, $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        return $this->store->increment($this->key($key), $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->store->decrement($this->key($key), $value);
    }

    public function forever($key, $value)
    {
        return $this->store->forever($this->key($key), $value);
    }

    /** Part of the contract since Laravel 13. */
    public function touch($key, $seconds)
    {
        return $this->store->touch($this->key($key), $seconds);
    }

    public function forget($key)
    {
        return $this->store->forget($this->key($key));
    }

    /** No store can empty a part of itself, and emptying all of it concerns the other tenants. */
    public function flush()
    {
        if (app(TenantManager::class)->current()) {
            throw new BadMethodCallException('This would empty the cache of all tenants. Use tags, or flush outside of a tenant.');
        }

        return $this->store->flush();
    }

    public function getPrefix()
    {
        return $this->store->getPrefix().$this->key('');
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        return $this->store->lock($this->key($name), $seconds, $owner);
    }

    public function restoreLock($name, $owner)
    {
        return $this->store->restoreLock($this->key($name), $owner);
    }

    /** Methods that only some stores have. Inside a tenant they could take a key past the prefix. */
    public function __call(string $method, array $arguments)
    {
        if (! in_array($method, self::HARMLESS, true) && app(TenantManager::class)->current()) {
            throw new BadMethodCallException("$method() of the cache store does not know about tenants.");
        }

        return $this->store->$method(...$arguments);
    }

    public function __clone()
    {
        $this->store = clone $this->store;
    }

    private function key(string $key): string
    {
        $tenant = app(TenantManager::class)->current();

        return $tenant ? "tenant:{$tenant->uuid}:$key" : $key;
    }
}
