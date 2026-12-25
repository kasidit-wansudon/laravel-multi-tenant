<?php

namespace OakStack\Tenancy\Concerns;

use Illuminate\Database\Eloquent\Builder;
use OakStack\Tenancy\Exceptions\WrongTenant;
use OakStack\Tenancy\Scopes\TenantScope;
use OakStack\Tenancy\TenantManager;

/**
 * For a table in the central database that all tenants share and that has a tenant_id. Queries see
 * the rows of the active tenant only, new rows belong to it, and rows of others cannot be saved.
 */
trait BelongsToTenant
{
    use UsesCentralConnection;

    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);
    }

    /** For reports of the operator: a query over the rows of everybody. */
    public static function ofAllTenants(): Builder
    {
        return static::withoutGlobalScope(TenantScope::class);
    }

    // These two and not model events, because saveQuietly() skips events.

    protected function performInsert(Builder $query)
    {
        $this->tenant_id ??= app(TenantManager::class)->currentOrFail()->id;
        $this->mustBelongToCurrentTenant($this->tenant_id);

        return parent::performInsert($query);
    }

    protected function setKeysForSaveQuery($query)
    {
        $this->mustBelongToCurrentTenant($this->tenant_id);
        $this->mustBelongToCurrentTenant($this->getOriginal('tenant_id'));

        return parent::setKeysForSaveQuery($query);
    }

    private function mustBelongToCurrentTenant(mixed $tenantId): void
    {
        if ((int) $tenantId !== app(TenantManager::class)->currentOrFail()->id) {
            throw new WrongTenant(static::class);
        }
    }
}
