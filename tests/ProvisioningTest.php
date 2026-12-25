<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Provisioner;
use OakStack\Tenancy\TenantDatabase;
use OakStack\Tenancy\TenantRole;
use OakStack\Tenancy\TenantStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

class ProvisioningTest extends TestCase
{
    public function test_create_from_the_command_line(): void
    {
        $owner = User::create(['name' => 'Ann']);

        $this->artisan('tenant:create', ['--name' => 'Initech Ltd', '--subdomain' => 'initech', '--owner' => $owner->id])->assertSuccessful();

        $tenant = Tenant::named('initech');
        $this->assertSame(TenantStatus::Active, $tenant->status);
        $this->assertSame(TenantRole::Owner, $tenant->roleOf($owner));
        $this->assertMatchesRegularExpression('/^tenant_[0-9a-f]{32}$/', $tenant->database_name);
        $this->assertSame([], $this->notesOf($tenant));
        $this->artisan('tenant:list')->expectsOutputToContain('Initech Ltd')->assertSuccessful();
        $this->artisan('tenant:create', ['--name' => 'x', '--subdomain' => 'x', '--owner' => 999])->assertFailed();
    }

    #[DataProvider('badNames')]
    public function test_names_that_are_no_subdomain_or_taken_are_refused(string $subdomain): void
    {
        $this->artisan('tenant:create', ['--name' => 'X', '--subdomain' => $subdomain])->assertFailed();

        $this->assertSame(2, Tenant::count());
    }

    public static function badNames(): array
    {
        return array_map(fn ($name) => [$name], ['', 'acme', 'www', 'Initech', 'a.b', '-a', 'a-', 'a_b', "a\n", 'a`; drop', str_repeat('a', 64)]);
    }

    public function test_a_failed_creation_leaves_nothing_behind(): void
    {
        $databases = $this->databases();
        config(['tenancy.migrations' => __DIR__.'/fixtures/broken_migrations']);

        try {
            $this->tenant('initech');
            $this->fail('The broken migration was ignored.');
        } catch (RuntimeException $e) {
            $this->assertSame('This migration is broken.', $e->getMessage());
        }

        $this->assertNull(Tenant::firstWhere('subdomain', 'initech'));
        $this->assertSame($databases, $this->databases());
        $this->assertNull($this->tenancy()->current());

        config(['tenancy.migrations' => __DIR__.'/fixtures/tenant_migrations']);
        $this->assertSame(TenantStatus::Active, $this->tenant('initech')->status);   // the name is free again
    }

    public function test_a_creation_that_was_killed_can_be_finished(): void
    {
        $tenant = Tenant::create(['name' => 'Initech', 'subdomain' => 'initech']);
        $this->app->make(TenantDatabase::class)->create($tenant);
        $tenant->run(fn () => Schema::create('notes', fn ($table) => $table->id()));   // half a migration

        $this->artisan('tenant:migrate')->assertSuccessful();
        $this->assertSame(TenantStatus::Pending, $tenant->refresh()->status);   // somebody may be at it right now

        $this->artisan('tenant:migrate --tenant=initech')->assertSuccessful();
        $this->assertSame(TenantStatus::Active, $tenant->refresh()->status);
        $this->note($tenant, 'works');
        $this->assertSame(['works'], $this->notesOf($tenant));
    }

    public function test_an_active_tenant_is_never_created_a_second_time(): void
    {
        $this->note($this->acme, 'precious');
        $this->acme->status = TenantStatus::Pending;   // read a moment before somebody else finished it

        try {
            $this->app->make(Provisioner::class)->finish($this->acme);
            $this->fail('It was created again.');
        } catch (RuntimeException) {
            $this->assertSame(['precious'], $this->notesOf($this->acme));
        }
    }

    public function test_one_broken_tenant_does_not_stop_the_others(): void
    {
        $this->acme->run(fn () => Schema::drop('notes'));
        $this->acme->run(fn () => DB::table('migrations')->delete());
        $this->globex->run(fn () => DB::table('migrations')->delete());   // its notes table exists already: fails
        $initech = $this->tenant('initech');
        $initech->run(fn () => Schema::drop('notes'));
        $initech->run(fn () => DB::table('migrations')->delete());

        $this->artisan('tenant:migrate')->expectsOutputToContain('Not migrated: globex.')->assertFailed();

        $this->assertSame([], $this->notesOf($this->acme));
        $this->assertSame([], $this->notesOf($initech));
        $this->assertNull($this->tenancy()->current());
    }

    /** `migrate --force` would create an empty database and call it a success. */
    public function test_a_lost_database_is_reported_and_not_replaced_by_an_empty_one(): void
    {
        $this->app->make(TenantDatabase::class)->drop($this->acme);
        $databases = $this->databases();

        $this->artisan('tenant:migrate --tenant=acme')->assertFailed();

        $this->assertSame($databases, $this->databases());
        $this->expectException(Throwable::class);
        $this->notesOf($this->acme);
    }

    public function test_seeding_needs_a_tenant_and_a_seeder(): void
    {
        $this->artisan('tenant:seed', ['--tenant' => 'acme', '--class' => NoteSeeder::class])->assertSuccessful();
        $this->artisan('tenant:seed', ['--class' => NoteSeeder::class])->assertFailed();
        $this->artisan('tenant:seed --tenant=acme')->assertFailed();

        $this->assertSame(['seeded'], $this->notesOf($this->acme));
        $this->assertSame([], $this->notesOf($this->globex));
        $this->assertSame([], $this->strayNotes());
    }

    public function test_creating_inside_of_a_tenant_registers_in_the_central_database(): void
    {
        $this->acme->run(fn () => $this->tenant('initech'));

        $this->assertDatabaseHas('tenants', ['subdomain' => 'initech', 'status' => 'active']);

        try {   // the tenant and its owner are one transaction there
            $this->acme->run(fn () => $this->tenant('hooli', (new User)->forceFill(['id' => 999])));
            $this->fail('There is no user 999.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('tenants', ['subdomain' => 'hooli']);
        }
    }

    public function test_the_same_subdomain_twice(): void
    {
        $this->expectException(ValidationException::class);
        $this->tenant('acme');
    }

    private function databases(): array
    {
        $names = match (DB::getDriverName()) {
            'sqlite' => array_map(basename(...), glob(self::$directory.'/tenants/*')),
            'mysql' => array_column(DB::select("select schema_name as name from information_schema.schemata where schema_name like 'tenant%'"), 'name'),
            'pgsql' => array_column(DB::select("select datname as name from pg_database where datname like 'tenant%'"), 'name'),
        };
        sort($names);

        return $names;
    }
}
