<?php

namespace OakStack\Tenancy\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use OakStack\Tenancy\Models\Tenant;

class SeedTenant extends Command
{
    use ConfirmableTrait;

    protected $signature = 'tenant:seed
                            {--tenant= : subdomain or uuid}
                            {--class= : seeder in Database\Seeders, or a full class name}
                            {--force : do not ask in production}';

    protected $description = 'Run a seeder inside a tenant';

    public function handle(): int
    {
        // Both have to be named. Demo data in the databases of all customers is not a good default.
        if (! $this->option('tenant') || ! $this->option('class')) {
            $this->components->error('Name the tenant and the seeder: tenant:seed --tenant=acme --class=DemoSeeder');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        return Tenant::named($this->option('tenant'))->run(fn (Tenant $tenant) => $this->call('db:seed', [
            '--database' => $tenant->connection_name,
            '--class' => $this->option('class'),
            '--force' => true,
        ]));
    }
}
