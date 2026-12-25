<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use OakStack\Tenancy\TenantManager;
use RuntimeException;

/** Writes down where it ran. */
class WriteNote implements ShouldQueue
{
    use Queueable;

    public static array $log = [];

    public function __construct(public string $text) {}

    public function handle(TenantManager $tenants): void
    {
        self::$log[] = [$this->text, $tenants->current()?->subdomain ?? 'central'];
        Note::create(['text' => $this->text]);
    }
}

/** Holds a record of a tenant, which the worker has to read from the right database. */
class ShoutNote implements ShouldQueue
{
    use Queueable;

    public function __construct(public Note $note) {}

    public function handle(): void
    {
        $this->note->update(['text' => strtoupper($this->note->text)]);
        WriteNote::dispatch('from a job');
    }
}

class FailingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('This job fails.');
    }

    public function failed(): void
    {
        Note::create(['text' => 'failed']);
    }
}
