<?php

namespace OakStack\Tenancy\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use LogicException;
use OakStack\Tenancy\TenantManager;

/** tenant.member lets every member in, tenant.member:owner,admin only these roles. */
class RequireMember
{
    public function __construct(private TenantManager $tenants) {}

    public function handle(Request $request, Closure $next, string ...$roles): mixed
    {
        $user = $request->user() ?? throw new AuthenticationException;

        // User 5 of a tenant database would be taken for user 5 of the central one.
        if ($user->getConnection()->getName() !== $this->tenants->centralConnection()) {
            throw new LogicException($user::class.' was read from a tenant database. Add the trait UsesCentralConnection to it.');
        }

        $role = $this->tenants->currentOrFail()->roleOf($user);

        abort_if($role === null || ($roles && ! in_array($role->value, $roles, true)), 403);

        return $next($request);
    }
}
