<?php

namespace OakStack\Tenancy\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use OakStack\Tenancy\TenantManager;

class TenantScope implements Scope
{
    /** Without an active tenant this throws. "Everything" would be the wrong answer to a forgotten middleware. */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('tenant_id'), app(TenantManager::class)->currentOrFail()->id);
    }
}
