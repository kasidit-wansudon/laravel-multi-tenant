<?php

namespace OakStack\Tenancy\Middleware;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use OakStack\Tenancy\Exceptions\TenantNotFound;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\TenantManager;
use OakStack\Tenancy\TenantStatus;

/**
 * Finds the tenant of a request and opens its database. The header only selects a tenant, like the
 * subdomain does. It proves nothing; that is the job of "auth" and "tenant.member".
 */
class IdentifyTenant
{
    public function __construct(private TenantManager $tenants, private Application $app) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $tenant = $this->find($request);

        match ($tenant->status) {
            TenantStatus::Active => null,
            TenantStatus::Pending => abort(503, 'This account is being set up.', ['Retry-After' => 10]),
            TenantStatus::Suspended => abort(403, 'This account is suspended.'),
            TenantStatus::Cancelled => throw new TenantNotFound($tenant->subdomain),
        };

        $this->tenants->enter($tenant);

        return $next($request);
    }

    /**
     * The tenant stays open until the very end of the request and not only until there is a response:
     * a streamed download, defer() and dispatchAfterResponse() run after that and need it.
     */
    public function terminate(): void
    {
        $this->app->terminating(fn () => $this->tenants->leave());
    }

    private function find(Request $request): Tenant
    {
        $subdomain = $this->subdomain($request->getHost());
        $uuid = ($header = config('tenancy.header')) ? $request->header($header) : null;

        if ($uuid !== null && ! Str::isUuid($uuid)) {
            throw new TenantNotFound($uuid);
        }

        $tenant = match (true) {
            $subdomain !== null => Tenant::firstWhere('subdomain', $subdomain),
            $uuid !== null => Tenant::firstWhere('uuid', strtolower($uuid)),
            default => null,
        } ?? throw new TenantNotFound($subdomain ?? $uuid ?? $request->getHost());

        abort_if($uuid !== null && strtolower($uuid) !== $tenant->uuid, 400, 'The host and the '.$header.' header name different tenants.');

        return $tenant;
    }

    /**
     * "acme" for acme.example.com. Null for hosts that are no tenant, such as api.example.com, where
     * the header is the way to say which one is meant.
     */
    private function subdomain(string $host): ?string
    {
        $suffix = '.'.config('tenancy.central_domain');
        $name = str_ends_with($host, $suffix) ? substr($host, 0, -strlen($suffix)) : '';

        return $name === '' || in_array($name, config('tenancy.reserved_subdomains'), true) ? null : $name;
    }
}
