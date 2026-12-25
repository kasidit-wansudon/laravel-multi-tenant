<?php

namespace OakStack\Tenancy;

use Closure;
use Illuminate\Broadcasting\PendingBroadcast;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use OakStack\Tenancy\Exceptions\NoTenant;
use OakStack\Tenancy\Models\Tenant;

/**
 * Knows whose turn it is. Tenants are kept on a stack, because one can be opened while another is
 * active: a job that runs at once, a report over all tenants, a look into the central database.
 */
class TenantManager
{
    /** @var list<Tenant|null> null stands for the central database */
    private array $stack = [];

    public function __construct(private TenantDatabase $databases, private string $central) {}

    public function current(): ?Tenant
    {
        return end($this->stack) ?: null;
    }

    public function currentOrFail(): Tenant
    {
        return $this->current() ?? throw new NoTenant;
    }

    public function centralConnection(): string
    {
        return $this->central;
    }

    /** Runs something inside a tenant and comes back afterwards, whatever happens. */
    public function run(Tenant|string $tenant, Closure $do): mixed
    {
        return $this->within($tenant instanceof Tenant ? $tenant : Tenant::named($tenant), $do);
    }

    /** Runs something outside of any tenant. */
    public function central(Closure $do): mixed
    {
        return $this->within(null, $do);
    }

    /**
     * For something that runs later: app()->terminating($tenancy->bind(fn () => ...)). It gets the
     * tenant of now and not the one that happens to be active then.
     */
    public function bind(Closure $do): Closure
    {
        $tenant = $this->current();

        return fn () => $this->within($tenant, $do);
    }

    /**
     * For code that has a beginning and an end in different places, such as a middleware. Returns
     * what leave() needs to come back to the state of now.
     */
    public function enter(?Tenant $tenant): int
    {
        $depth = count($this->stack);

        if ($tenant) {
            $this->databases->connect($tenant);
        }

        $this->stack[] = $tenant;
        $this->activate();

        return $depth;
    }

    public function leave(int $depth = 0): void
    {
        $left = array_filter(array_splice($this->stack, $depth));
        $this->activate();

        // A closed connection is taken out of the config. Whatever still holds on to it, a cursor or a
        // model that was handed outside, gets an error now and not somebody else's data.
        foreach ($left as $tenant) {
            if (! $this->isOpen($tenant)) {
                $this->databases->disconnect($tenant);
            }
        }
    }

    private function within(?Tenant $tenant, Closure $do): mixed
    {
        $depth = $this->enter($tenant);

        try {
            return $this->queueNow($do($tenant));
        } finally {
            $this->leave($depth);
        }
    }

    /**
     * `run(fn () => SendInvoice::dispatch())` returns an object that queues the job when it is thrown
     * away, which happens here. Outside, the job would belong to nobody. The same for a list of them,
     * as in `run(fn () => $users->map(fn ($user) => Remind::dispatch($user)))`.
     */
    private function queueNow(mixed $result): mixed
    {
        $keep = fn ($value) => $value instanceof PendingDispatch || $value instanceof PendingBroadcast ? null : $value;

        return match (true) {
            is_array($result) => array_map($keep, $result),
            $result instanceof Collection => $result->transform($keep),
            default => $keep($result),
        };
    }

    private function activate(): void
    {
        DB::setDefaultConnection($this->current()?->connection_name ?? $this->central);
    }

    private function isOpen(Tenant $tenant): bool
    {
        return in_array($tenant->uuid, array_map(fn (?Tenant $open) => $open?->uuid, $this->stack), true);
    }
}
