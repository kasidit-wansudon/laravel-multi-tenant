<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Support\Facades\Gate;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\TenantRole;
use OakStack\Tenancy\TenantStatus;

class ApiTest extends TestCase
{
    private User $owner;

    private User $member;

    private User $operator;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->member, $this->operator] = array_map(fn ($name) => User::create(['name' => $name]), ['Owner', 'Member', 'Operator']);
        $this->acme->addMember($this->owner, TenantRole::Owner)->addMember($this->member);
        $this->path = "http://app.test/api/tenants/{$this->acme->uuid}";
        Gate::define('manageTenants', fn (User $user) => $user->name === 'Operator');
    }

    public function test_registration(): void
    {
        $input = ['name' => 'Initech', 'subdomain' => 'initech', 'status' => 'cancelled', 'database_name' => 'mysql'];

        $this->postJson('http://app.test/api/tenants', $input)->assertUnauthorized();
        $this->actingAs($this->member)->postJson('http://app.test/api/tenants', $input)->assertForbidden();   // the gate is not defined

        Gate::define('createTenants', fn (User $user) => true);
        $this->postJson('http://app.test/api/tenants', $input)->assertCreated()
            ->assertJsonPath('data.subdomain', 'initech')->assertJsonPath('data.status', 'active')->assertJsonMissingPath('data.database_name');
        $this->postJson('http://app.test/api/tenants', $input)->assertJsonValidationErrorFor('subdomain');

        $tenant = Tenant::named('initech');
        $this->assertStringStartsWith('tenant_', $tenant->database_name);
        $this->assertSame(TenantRole::Owner, $tenant->roleOf($this->member));
    }

    public function test_members_see_their_tenant_and_nobody_else_does(): void
    {
        $this->actingAs($this->member)->getJson($this->path)->assertOk()->assertJsonPath('data.name', 'Acme');
        $this->getJson("http://app.test/api/tenants/{$this->globex->uuid}")->assertNotFound();
        $this->getJson('http://app.test/api/tenants/1')->assertNotFound();
        $this->actingAs($this->operator)->getJson($this->path)->assertOk();
    }

    public function test_settings(): void
    {
        $this->actingAs($this->member)->putJson($this->path, ['settings' => ['color' => 'red']])->assertForbidden();
        $this->actingAs($this->owner)
            ->putJson($this->path, ['settings' => ['color' => 'red'], 'subdomain' => 'globex2', 'status' => 'suspended'])
            ->assertOk()->assertJsonPath('data.settings.color', 'red')
            ->assertJsonPath('data.subdomain', 'acme')->assertJsonPath('data.status', 'active');
        $this->putJson("http://app.test/api/tenants/{$this->globex->uuid}", ['name' => 'x'])->assertNotFound();
    }

    public function test_suspending_is_for_the_operator_and_can_be_undone(): void
    {
        $this->actingAs($this->owner)->postJson("$this->path/suspend")->assertForbidden();

        $this->actingAs($this->operator)->postJson("$this->path/suspend")->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->actingAs($this->owner)->postJson("$this->path/resume")->assertForbidden();
        $this->actingAs($this->operator)->postJson("$this->path/resume")->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_cancelling_is_final_and_keeps_the_data(): void
    {
        $this->note($this->acme, 'kept');

        $this->actingAs($this->member)->deleteJson($this->path)->assertForbidden();
        $this->actingAs($this->owner)->deleteJson($this->path)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($this->operator)->postJson("$this->path/resume")->assertStatus(409);

        $this->assertSame(TenantStatus::Cancelled, $this->acme->refresh()->status);
        $this->assertSame(['kept'], $this->notesOf($this->acme));
        $this->artisan('tenant:create --name=New --subdomain=acme')->assertFailed();   // old links must not lead to somebody else
    }
}
