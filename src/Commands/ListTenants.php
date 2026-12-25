<?php

namespace OakStack\Tenancy\Commands;

use Illuminate\Console\Command;
use OakStack\Tenancy\Models\Tenant;

class ListTenants extends Command
{
    protected $signature = 'tenant:list';

    protected $description = 'List all tenants';

    public function handle(): int
    {
        $this->table(['Subdomain', 'Name', 'Status', 'UUID', 'Database'], Tenant::orderBy('subdomain')->get()->map(
            fn (Tenant $tenant) => [$tenant->subdomain, $tenant->name, $tenant->status->value, $tenant->uuid, $tenant->database_name]
        ));

        return self::SUCCESS;
    }
}
