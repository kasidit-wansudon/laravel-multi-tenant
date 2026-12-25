<?php

namespace OakStack\Tenancy\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use OakStack\Tenancy\Exceptions\NoTenant;
use OakStack\Tenancy\Exceptions\WrongTenant;

/** Invoice is one table in the central database for all tenants. */
class SharedTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->acme->run(fn () => Invoice::create(['number' => 'A-1']));
        $this->globex->run(fn () => Invoice::create(['number' => 'G-1']));
    }

    public function test_queries_see_the_rows_of_the_active_tenant(): void
    {
        $this->assertSame(2, DB::table('invoices')->count());

        $this->acme->run(function () {
            $this->assertSame(['A-1'], Invoice::pluck('number')->all());
            $this->assertNull(Invoice::firstWhere('number', 'G-1'));
            $this->assertSame(['A-1'], Invoice::where('number', 'x')->orWhere('number', '!=', 'x')->pluck('number')->all());
            $this->assertSame(1, Invoice::query()->update(['number' => 'A-2']));
            $this->assertSame(1, Invoice::query()->delete());
        });

        $this->assertSame(['G-1'], Invoice::ofAllTenants()->pluck('number')->all());
    }

    public function test_a_query_belongs_to_the_tenant_that_runs_it(): void
    {
        $query = $this->acme->run(fn () => Invoice::query());

        $this->assertSame(['G-1'], $this->globex->run(fn () => $query->pluck('number')->all()));
    }

    public function test_without_a_tenant_there_is_an_error_and_not_everything(): void
    {
        $invoice = $this->acme->run(fn () => Invoice::first());

        foreach ([fn () => Invoice::all(), fn () => Invoice::count(), fn () => Invoice::create(['number' => 'x']), fn () => $invoice->delete()] as $attempt) {
            $this->assertThrown(NoTenant::class, $attempt);
        }
    }

    public function test_nobody_writes_for_somebody_else(): void
    {
        $theirs = $this->globex->run(fn () => Invoice::first());

        $this->acme->run(function () use ($theirs) {
            $mine = Invoice::first();

            $attempts = [
                fn () => Invoice::create(['number' => 'x', 'tenant_id' => $this->globex->id]),
                fn () => (new Invoice(['number' => 'x', 'tenant_id' => $this->globex->id]))->saveQuietly(),
                fn () => $mine->update(['tenant_id' => $this->globex->id]),
                fn () => $theirs->update(['number' => 'x']),
                fn () => $theirs->fill(['number' => 'x'])->saveQuietly(),
                fn () => $theirs->fill(['tenant_id' => $this->acme->id])->save(),
                fn () => $theirs->delete(),
            ];

            foreach ($attempts as $attempt) {
                $this->assertThrown(WrongTenant::class, $attempt);
            }
        });

        $this->assertSame(
            [[$this->acme->id, 'A-1'], [$this->globex->id, 'G-1']],
            Invoice::ofAllTenants()->orderBy('number')->get()->map(fn ($invoice) => [$invoice->tenant_id, $invoice->number])->all(),
        );
    }

    private function assertThrown(string $exception, Closure $attempt): void
    {
        try {
            $attempt();
        } catch (NoTenant|WrongTenant $e) {
            $this->assertInstanceOf($exception, $e);

            return;
        }

        $this->fail("$exception was not thrown.");
    }
}
