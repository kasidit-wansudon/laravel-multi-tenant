<?php

namespace OakStack\Tenancy\Commands;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Provisioner;

class CreateTenant extends Command
{
    protected $signature = 'tenant:create
                            {--name= : like "ACME Corp"}
                            {--subdomain= : like acme}
                            {--owner= : id of the user who becomes the owner}';

    protected $description = 'Create a tenant with its database';

    public function handle(Provisioner $provisioner): int
    {
        $owner = null;

        if ($this->option('owner') !== null && ! $owner = Tenant::userModel()::find($this->option('owner'))) {
            $this->components->error("There is no user with the id \"{$this->option('owner')}\".");

            return self::FAILURE;
        }

        try {
            $tenant = $provisioner->create(['name' => $this->option('name'), 'subdomain' => $this->option('subdomain')], $owner);
        } catch (ValidationException $e) {
            $this->components->error(implode(' ', $e->validator->errors()->all()));

            return self::FAILURE;
        }

        $this->components->info("Created {$tenant->subdomain}.");
        $this->components->twoColumnDetail('uuid', $tenant->uuid);
        $this->components->twoColumnDetail('database', $tenant->database_name);

        return self::SUCCESS;
    }
}
