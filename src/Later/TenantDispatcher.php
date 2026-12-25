<?php

namespace OakStack\Tenancy\Later;

use Illuminate\Bus\Dispatcher;
use OakStack\Tenancy\TenantManager;

/** dispatchAfterResponse() runs the job in the tenant that asked for it, not in the last one that is open. */
class TenantDispatcher extends Dispatcher
{
    public function dispatchAfterResponse($command, $handler = null)
    {
        if (! ($this->allowsDispatchingAfterResponses ?? true)) {
            return parent::dispatchAfterResponse($command, $handler);
        }

        $this->container->terminating(app(TenantManager::class)->bind(
            fn () => rescue(fn () => $this->dispatchSync($command, $handler))
        ));
    }
}
