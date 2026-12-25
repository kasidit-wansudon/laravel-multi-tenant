<?php

namespace OakStack\Tenancy\Concerns;

use OakStack\Tenancy\TenantManager;

/** For models that live in the central database whoever is active: users, plans, invoices. */
trait UsesCentralConnection
{
    public function getConnectionName(): string
    {
        return app(TenantManager::class)->centralConnection();
    }
}
