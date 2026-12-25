<?php

namespace OakStack\Tenancy\Cache;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\FailoverStore;
use Illuminate\Cache\Repository;

/** Puts a TenantStore around every cache store of the application. */
class TenantCacheManager extends CacheManager
{
    public function build(array $config)
    {
        $repository = parent::build($config);

        // A failover store asks other stores of this manager, which are wrapped themselves.
        if ($repository instanceof Repository && ! $repository->getStore() instanceof FailoverStore) {
            $repository->setStore(new TenantStore($repository->getStore()));
        }

        return $repository;
    }
}
