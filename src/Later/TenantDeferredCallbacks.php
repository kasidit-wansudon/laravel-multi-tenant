<?php

namespace OakStack\Tenancy\Later;

use Closure;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use OakStack\Tenancy\TenantManager;

/** defer() remembers its tenant. So do Cache::flexible() and the "deferred" queue connection, which use it. */
class TenantDeferredCallbacks extends DeferredCallbackCollection
{
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $value->callback = app(TenantManager::class)->bind(Closure::fromCallable($value->callback));

        parent::offsetSet($offset, $value);
    }
}
