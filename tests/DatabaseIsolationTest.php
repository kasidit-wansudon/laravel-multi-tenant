<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use OakStack\Tenancy\Exceptions\TenantNotFound;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\TenantDatabase;
use RuntimeException;

class DatabaseIsolationTest extends TestCase
{
    public function test_tenants_do_not_see_each_other(): void
    {
        $this->note($this->acme, 'secret of acme');
        $this->note($this->globex, 'secret of globex');

        $this->assertSame(['secret of acme'], $this->notesOf($this->acme));
        $this->assertSame(['secret of globex'], $this->notesOf($this->globex));
        $this->assertSame(['CENTRAL'], Note::pluck('text')->all());
        $this->assertNotSame($this->acme->database_name, $this->globex->database_name);
    }

    public function test_everything_that_uses_the_default_connection_follows(): void
    {
        $this->acme->run(function () {
            Schema::create('only_here', fn ($table) => $table->id());
            DB::table('notes')->insert(['text' => 'query builder']);
            DB::transaction(fn () => DB::statement("insert into notes (text) values ('statement')"));
        });

        $this->assertSame(['query builder', 'statement'], $this->notesOf($this->acme));
        $this->assertFalse(Schema::hasTable('only_here'));
        $this->assertFalse($this->globex->run(fn () => Schema::hasTable('only_here')));
    }

    /** Both records have the id 1. With one shared connection name this would overwrite the one of globex. */
    public function test_a_record_stays_in_its_database_while_another_tenant_is_active(): void
    {
        $this->note($this->globex, 'globex');

        $this->acme->run(function () {
            $note = Note::create(['text' => 'acme']);
            $this->globex->run(fn () => $note->update(['text' => 'acme, changed']));
            $this->tenancy()->central(fn () => $note->refresh()->update(['text' => $note->text.' twice']));
        });

        $this->assertSame(['acme, changed twice'], $this->notesOf($this->acme));
        $this->assertSame(['globex'], $this->notesOf($this->globex));
        $this->assertSame([], $this->strayNotes());
    }

    public function test_what_is_carried_out_of_a_tenant_fails_instead_of_reading_elsewhere(): void
    {
        $note = $this->note($this->acme, 'acme');
        $query = $this->acme->run(fn () => Note::query());
        $cursor = $this->acme->run(fn () => Note::cursor());

        $attempts = [
            'save' => fn () => $note->update(['text' => 'x']),
            'refresh' => fn () => $note->refresh(),
            'query' => fn () => $query->get(),
            'cursor' => fn () => $cursor->all(),
        ];

        foreach ($attempts as $name => $attempt) {
            foreach ([$attempt, fn () => $this->globex->run($attempt)] as $where) {
                try {
                    $where();
                    $this->fail("$name worked outside of the tenant");
                } catch (InvalidArgumentException $e) {
                    $this->assertStringContainsString('not configured', $e->getMessage());
                }
            }
        }

        $this->assertSame(['acme'], $this->notesOf($this->acme));
    }

    /** Laravel gives the connection of the user to the related model, and that is the central one. */
    public function test_the_relations_of_a_central_user_lead_into_the_tenant(): void
    {
        $ann = User::create(['name' => 'Ann']);

        $this->acme->run(function () use ($ann) {
            $ann->notes()->create(['text' => 'by Ann']);
            $ann->invoices()->create();
            $this->assertSame(['by Ann'], User::with('notes')->find($ann->id)->notes->pluck('text')->all());
            $this->assertSame(1, $ann->invoices()->count());   // a shared table is central for everybody
        });

        $this->assertSame(['by Ann'], $this->notesOf($this->acme));
        $this->assertSame(0, $this->globex->run(fn () => $ann->notes()->count() + $ann->invoices()->count()));
        $this->assertSame([], $this->strayNotes());
    }

    public function test_nesting_comes_back_to_where_it_was_also_after_an_exception(): void
    {
        $seen = [];
        $look = function () use (&$seen) {
            $seen[] = $this->tenancy()->current()?->subdomain ?? 'central';
        };

        $this->acme->run(function () use ($look) {
            try {
                $this->globex->run(function () use ($look) {
                    $look();
                    $this->tenancy()->central($look);
                    $this->acme->run($look);
                    $look();
                    throw new RuntimeException;
                });
            } catch (RuntimeException) {
                $look();
                Note::create(['text' => 'still acme']);   // the inner acme did not close the connection of the outer one
            }
        });
        $look();

        $this->assertSame(['globex', 'central', 'acme', 'globex', 'acme', 'central'], $seen);
        $this->assertSame(['still acme'], $this->notesOf($this->acme));
        $this->assertSame([], $this->notesOf($this->globex));
    }

    public function test_leaving_ends_everything_that_was_opened_since(): void
    {
        $this->acme->run(function () {
            $depth = $this->tenancy()->enter($this->globex);
            $this->tenancy()->enter($this->globex);   // somebody forgot to leave
            $this->tenancy()->enter(null);
            $this->tenancy()->leave($depth);

            $this->assertSame('acme', $this->tenancy()->current()->subdomain);
            $this->assertSame($this->acme->connection_name, DB::getDefaultConnection());
        });
    }

    public function test_connections_are_closed_and_forgotten(): void
    {
        $this->notesOf($this->acme);

        $this->assertSame([], preg_grep('/^tenant-/', array_keys(config('database.connections'))));
        $this->assertSame([], preg_grep('/^tenant-/', array_keys(DB::getConnections())));
        $this->assertSame($this->tenancy()->centralConnection(), DB::getDefaultConnection());
    }

    /** DB_URL holds a database name, and Laravel lets it win over "database". */
    public function test_a_database_url_does_not_send_all_tenants_to_the_central_database(): void
    {
        config(['database.connections.by_url' => [
            'driver' => 'mysql', 'url' => 'mysql://root:secret@db.internal:3307/central', 'database' => 'ignored',
        ], 'tenancy.template_connection' => 'by_url']);

        $config = $this->connectionOf($this->acme);

        $this->assertSame($this->acme->database_name, $config['database']);
        $this->assertSame(['db.internal', 3307, 'secret'], [$config['host'], $config['port'], $config['password']]);
        $this->assertArrayNotHasKey('url', $config);
    }

    public function test_read_replicas_do_not_name_the_database(): void
    {
        config(['database.connections.split' => [
            'driver' => 'mysql', 'database' => 'central', 'host' => 'x',
            'read' => [['host' => 'r1', 'database' => 'central'], ['host' => 'r2', 'database' => 'central']],
            'write' => ['host' => 'w', 'database' => 'central'],
        ], 'tenancy.template_connection' => 'split']);

        $config = $this->connectionOf($this->acme);

        $this->assertSame([['host' => 'r1'], ['host' => 'r2']], $config['read']);
        $this->assertSame(['host' => 'w'], $config['write']);
    }

    public function test_unknown_names_are_an_error(): void
    {
        $this->assertSame('Acme', $this->tenancy()->run('acme', fn (Tenant $tenant) => $tenant->name));
        $this->assertSame('Acme', $this->tenancy()->run($this->acme->uuid, fn (Tenant $tenant) => $tenant->name));

        $this->expectException(TenantNotFound::class);
        $this->tenancy()->run('nobody', fn () => null);
    }

    private function connectionOf(Tenant $tenant): array
    {
        $this->app->make(TenantDatabase::class)->connect($tenant);

        try {
            return config("database.connections.{$tenant->connection_name}");
        } finally {
            config(['tenancy.template_connection' => null]);
        }
    }
}
