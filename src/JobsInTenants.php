<?php

namespace OakStack\Tenancy;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use OakStack\Tenancy\Exceptions\TenantNotFound;
use OakStack\Tenancy\Models\Tenant;
use WeakMap;

/**
 * Writes the tenant into every job, mail, listener and notification that is queued, and opens it
 * before the worker unpacks the job. A job from outside a tenant runs outside of one.
 */
class JobsInTenants
{
    /** @var WeakMap<Job, int> */
    private WeakMap $running;

    public function __construct(private TenantManager $tenants)
    {
        $this->running = new WeakMap;
    }

    public function payload(): array
    {
        return ['tenant' => $this->tenants->current()?->uuid];
    }

    public function before(JobProcessing $event): void
    {
        if ($event->job instanceof SyncJob) {
            return;   // it runs right where it was dispatched, and Laravel 11 does not announce its end
        }

        $uuid = $event->job->payload()['tenant'] ?? null;
        $tenant = $uuid ? Tenant::named($uuid) : null;

        if ($tenant?->status === TenantStatus::Cancelled) {
            throw new TenantNotFound($uuid);
        }

        $this->running[$event->job] = $this->tenants->enter($tenant);
    }

    /** The last event of an attempt, after failed() of the job. */
    public function after(JobAttempted $event): void
    {
        if (isset($this->running[$event->job])) {
            $this->tenants->leave($this->running[$event->job]);
            unset($this->running[$event->job]);
        }
    }
}
