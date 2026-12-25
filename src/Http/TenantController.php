<?php

namespace OakStack\Tenancy\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Provisioner;
use OakStack\Tenancy\TenantRole;
use OakStack\Tenancy\TenantStatus;

/** The gate "manageTenants" is for the operator of the platform. A gate that is not defined refuses. */
class TenantController
{
    public function store(Request $request, Provisioner $provisioner): JsonResponse
    {
        Gate::authorize('createTenants');

        return $this->show($request, $provisioner->create($request->all(), $request->user())->uuid)->setStatusCode(201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $tenant = $this->tenant($request, $uuid, ...TenantRole::cases());

        return response()->json(['data' => [
            ...$tenant->only('uuid', 'name', 'subdomain', 'status', 'settings'),
            'created_at' => $tenant->created_at->toIso8601ZuluString(),
        ]]);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $this->tenant($request, $uuid, TenantRole::Owner, TenantRole::Admin)->update($request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'settings' => ['sometimes', 'array'],
        ]));

        return $this->show($request, $uuid);
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        return $this->move($request, $this->tenant($request, $uuid, TenantRole::Owner),
            [TenantStatus::Active, TenantStatus::Suspended], TenantStatus::Cancelled);
    }

    public function suspend(Request $request, string $uuid): JsonResponse
    {
        return $this->move($request, $this->tenant($request, $uuid), [TenantStatus::Active], TenantStatus::Suspended);
    }

    public function resume(Request $request, string $uuid): JsonResponse
    {
        return $this->move($request, $this->tenant($request, $uuid), [TenantStatus::Suspended], TenantStatus::Active);
    }

    /** Who has nothing to do with a tenant gets a 404 and does not learn that it exists. */
    private function tenant(Request $request, string $uuid, TenantRole ...$roles): Tenant
    {
        $tenant = Tenant::named($uuid);

        if (Gate::allows('manageTenants')) {
            return $tenant;
        }

        $role = $tenant->roleOf($request->user());
        abort_if($role === null, 404);
        abort_unless(in_array($role, $roles, true), 403);

        return $tenant;
    }

    /** One statement, so that a resume cannot bring back what was cancelled a moment ago. */
    private function move(Request $request, Tenant $tenant, array $from, TenantStatus $to): JsonResponse
    {
        $moved = Tenant::whereKey($tenant->id)->whereIn('status', $from)->update(['status' => $to]);

        abort_unless($moved || $tenant->refresh()->status === $to, 409, "The tenant is {$tenant->status->value}.");

        return $this->show($request, $tenant->uuid);
    }
}
