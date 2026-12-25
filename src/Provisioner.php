<?php

namespace OakStack\Tenancy;

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Console\Kernel as Artisan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OakStack\Tenancy\Models\Tenant;
use RuntimeException;
use Throwable;

/** Creates tenants with their database and keeps the tables up to date. */
class Provisioner
{
    public function __construct(private TenantManager $tenants, private TenantDatabase $databases, private Artisan $artisan) {}

    /**
     * The row comes first, because its unique subdomain decides who wins if two people want the same
     * one. It says "pending" until the tables are there. If something fails, nothing is left behind.
     */
    public function create(array $input, ?Model $owner = null): Tenant
    {
        $input = Validator::validate($input, self::rules());

        return $this->tenants->central(function () use ($input, $owner) {
            try {
                $tenant = DB::transaction(function () use ($input, $owner) {
                    $tenant = Tenant::create($input);

                    return $owner ? $tenant->addMember($owner, TenantRole::Owner) : $tenant;
                });
            } catch (UniqueConstraintViolationException) {   // taken since the validation above
                throw ValidationException::withMessages(['subdomain' => __('validation.unique', ['attribute' => 'subdomain'])]);
            }

            try {
                return $this->finish($tenant);
            } catch (Throwable $e) {
                rescue(fn () => $this->databases->drop($tenant));
                $tenant->delete();

                throw $e;
            }
        });
    }

    /**
     * Creates the database of a pending tenant. One that is left over from an attempt that was killed
     * is thrown away first: nobody has ever been let into it.
     */
    public function finish(Tenant $tenant): Tenant
    {
        if ($tenant->refresh()->status !== TenantStatus::Pending) {   // as it is now: the next step drops a database
            throw new RuntimeException("The tenant {$tenant->subdomain} has a database already.");
        }

        $this->databases->drop($tenant);
        $this->databases->create($tenant);
        $this->migrate($tenant);

        $tenant->forceFill(['status' => TenantStatus::Active])->save();

        return $tenant;
    }

    public function migrate(Tenant $tenant, ?OutputStyle $output = null): void
    {
        $this->tenants->run($tenant, function () use ($tenant, $output) {
            // `migrate --force` creates a database that is missing. For a tenant that would hide the
            // loss of all its data behind empty tables, so this has to fail here.
            DB::connection()->getPdo();

            $status = $this->artisan->call('migrate', [
                '--database' => $tenant->connection_name,
                '--path' => config('tenancy.migrations'),
                '--realpath' => true,
                '--force' => true,
            ], $output);

            if ($status !== 0) {
                throw new RuntimeException("The migrations of {$tenant->subdomain} failed.");
            }
        });
    }

    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200'],
            'subdomain' => [
                'required', 'string',
                'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D',   // a DNS label
                Rule::notIn(config('tenancy.reserved_subdomains')),
                Rule::unique(Tenant::class),
            ],
            'settings' => ['sometimes', 'array'],
        ];
    }
}
