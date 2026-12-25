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

    /**
     * Laravel hands the connection of a model on to its relations, so $user->notes() would read and
     * write the central database. Here a related model says itself where it lives, by this trait or not.
     */
    protected function newRelatedInstance($class)
    {
        return new $class;
    }
}
