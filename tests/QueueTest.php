<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use OakStack\Tenancy\TenantDatabase;
use OakStack\Tenancy\TenantStatus;

/** One worker works for all tenants. */
class QueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WriteNote::$log = [];
    }

    public function test_jobs_run_in_the_tenant_that_dispatched_them(): void
    {
        $this->acme->run(fn () => WriteNote::dispatch('a'));
        WriteNote::dispatch('c');
        $this->globex->run(fn () => WriteNote::dispatch('g'));
        $this->assertSame(3, DB::table('jobs')->count());   // in the central database, where the worker looks

        $this->work();

        $this->assertSame([['a', 'acme'], ['c', 'central'], ['g', 'globex']], WriteNote::$log);
        $this->assertSame([['a'], ['g'], ['c']], [$this->notesOf($this->acme), $this->notesOf($this->globex), $this->strayNotes()]);
    }

    /** Each dispatch() returns an object that queues its job when it is thrown away. */
    public function test_a_list_of_dispatched_jobs_stays_in_the_tenant(): void
    {
        $this->acme->run(fn () => WriteNote::dispatch('one'));
        $this->acme->run(fn () => [WriteNote::dispatch('two'), 'kept']);
        $this->acme->run(fn () => collect(['three', 'four'])->map(fn ($text) => WriteNote::dispatch($text)));

        $this->work();

        $this->assertSame(['one', 'two', 'three', 'four'], $this->notesOf($this->acme));
        $this->assertSame([], $this->strayNotes());
        $this->assertSame([1 => 'kept'], array_filter($this->acme->run(fn () => [WriteNote::dispatch('five'), 'kept'])));
    }

    public function test_a_job_finds_its_record_and_passes_the_tenant_on(): void
    {
        $this->note($this->globex, 'quiet');
        $this->acme->run(fn () => ShoutNote::dispatch(Note::create(['text' => 'hello'])));

        $this->work();

        $this->assertSame(['HELLO', 'from a job'], $this->notesOf($this->acme));
        $this->assertSame(['quiet'], $this->notesOf($this->globex));
    }

    public function test_a_failing_job_fails_in_its_tenant_and_leaves_it(): void
    {
        $this->acme->run(fn () => FailingJob::dispatch());
        WriteNote::dispatch('next');

        $this->work();

        $this->assertSame(['failed'], $this->notesOf($this->acme));
        $this->assertSame([['next', 'central']], WriteNote::$log);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_a_retried_job_knows_its_tenant(): void
    {
        $this->acme->run(fn () => WriteNote::dispatch('again'));
        DB::table('failed_jobs')->insert([
            'uuid' => 'x', 'connection' => 'database', 'queue' => 'default', 'exception' => '', 'payload' => DB::table('jobs')->value('payload'),
        ]);
        DB::table('jobs')->delete();

        Artisan::call('queue:retry', ['id' => ['x']]);
        $this->work();

        $this->assertSame([['again', 'acme']], WriteNote::$log);
    }

    public function test_jobs_of_a_cancelled_tenant_are_not_run(): void
    {
        $this->acme->run(fn () => WriteNote::dispatch('too late'));
        $this->globex->run(fn () => WriteNote::dispatch('suspended'));
        $this->acme->forceFill(['status' => TenantStatus::Cancelled])->save();
        $this->globex->forceFill(['status' => TenantStatus::Suspended])->save();

        $this->work();

        $this->assertSame([['suspended', 'globex']], WriteNote::$log);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame([], $this->strayNotes());
    }

    /** The worker calls failed() of a job that it was not allowed to start. */
    public function test_the_failed_method_of_a_refused_job_does_not_reach_the_central_database(): void
    {
        $this->acme->run(fn () => FailingJob::dispatch());
        $this->globex->run(fn () => [FailingJob::dispatch(), WriteNote::dispatch('nobody is there')]);
        $this->acme->forceFill(['status' => TenantStatus::Cancelled])->save();
        $this->app->make(TenantDatabase::class)->drop($this->globex);
        $this->globex->delete();

        $this->work();

        $this->assertSame(['failed'], $this->notesOf($this->acme));
        $this->assertSame([], $this->strayNotes());
        $this->assertSame([], WriteNote::$log);
        $this->assertSame(3, DB::table('failed_jobs')->count());
    }

    public function test_a_job_that_runs_at_once_comes_back(): void
    {
        $this->acme->run(function () {
            WriteNote::dispatchSync('sync');
            $this->tenancy()->central(fn () => WriteNote::dispatch('central')->onConnection('sync'));
            $this->assertSame('acme', $this->tenancy()->current()->subdomain);
        });

        $this->assertSame([['sync', 'acme'], ['central', 'central']], WriteNote::$log);
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0]);

        $this->assertNull($this->tenancy()->current());
    }
}
