<?php

namespace OakStack\Tenancy\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Provisioner;
use OakStack\Tenancy\TenantStatus;
use Throwable;

class MigrateTenants extends Command
{
    use ConfirmableTrait;

    protected $signature = 'tenant:migrate
                            {--tenant= : subdomain or uuid; all active and suspended tenants if left out}
                            {--force : do not ask in production}';

    protected $description = 'Run the tenant migrations';

    public function handle(Provisioner $provisioner): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $tenants = $this->option('tenant') !== null
            ? [Tenant::named($this->option('tenant'))]
            : Tenant::whereIn('status', [TenantStatus::Active, TenantStatus::Suspended])->lazyById(100);

        $failed = [];

        // One broken database must not keep the others from being migrated.
        foreach ($tenants as $tenant) {
            $this->components->twoColumnDetail("<options=bold>{$tenant->subdomain}</>", $tenant->database_name);

            try {
                $tenant->status === TenantStatus::Pending
                    ? $provisioner->finish($tenant)
                    : $provisioner->migrate($tenant, $this->output);
            } catch (Throwable $e) {
                report($e);
                $failed[] = $tenant->subdomain;
                $this->components->error($e->getMessage());
            }
        }

        if ($failed) {
            $this->components->error('Not migrated: '.implode(', ', $failed).'.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
