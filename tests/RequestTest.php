<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Queue\DeferredQueue;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use LogicException;
use OakStack\Tenancy\TenantRole;
use OakStack\Tenancy\TenantStatus;
use PHPUnit\Framework\Attributes\DataProvider;

use function Illuminate\Support\defer;

class RequestTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->get('who', fn () => $this->tenancy()->current()?->subdomain ?? 'central')->middleware('tenant');
        $router->get('notes', fn () => Note::pluck('text'))->middleware('tenant');
        $router->get('central', fn () => Note::pluck('text'));
    }

    #[DataProvider('hosts')]
    public function test_the_host_decides(string $url, ?string $tenant): void
    {
        $response = $this->get($url);

        $tenant ? $response->assertOk()->assertContent($tenant) : $response->assertNotFound();
    }

    public static function hosts(): array
    {
        return [
            ['http://acme.app.test/who', 'acme'],
            ['http://globex.app.test:8080/who', 'globex'],
            ['http://ACME.App.Test/who', 'acme'],
            ['http://app.test/who', null],
            ['http://nobody.app.test/who', null],
            ['http://x.acme.app.test/who', null],
            ['http://acmeapp.test/who', null],
            ['http://acme.app.test.evil.example/who', null],
            ['http://acme.evil.example/who', null],
        ];
    }

    public function test_the_header_decides_where_there_is_no_subdomain(): void
    {
        $uuid = ['X-Tenant-ID' => $this->acme->uuid];

        $this->get('http://app.test/who', $uuid)->assertContent('acme');
        $this->get('http://api.app.test/who', $uuid)->assertContent('acme');
        $this->get('http://nobody.app.test/who', $uuid)->assertNotFound();
        $this->get('http://10.0.0.7/who', ['X-Tenant-ID' => strtoupper($this->acme->uuid)])->assertContent('acme');
        $this->get('http://acme.app.test/who', $uuid)->assertContent('acme');
        $this->get('http://globex.app.test/who', $uuid)->assertStatus(400);
        $this->get('http://app.test/who', ['X-Tenant-ID' => 'acme'])->assertNotFound();
        $this->get('http://app.test/who', ['X-Tenant-ID' => '0b0e6a3a-0000-4000-8000-000000000000'])->assertNotFound();

        config(['tenancy.header' => null]);
        $this->get('http://app.test/who', $uuid)->assertNotFound();
        $this->get('http://globex.app.test/who', $uuid)->assertContent('globex');
    }

    public function test_only_active_tenants_are_served(): void
    {
        foreach ([[TenantStatus::Pending, 503], [TenantStatus::Suspended, 403], [TenantStatus::Cancelled, 404], [TenantStatus::Active, 200]] as [$status, $code]) {
            $this->acme->forceFill(['status' => $status])->save();

            $this->get('http://acme.app.test/who')->assertStatus($code);
        }
    }

    public function test_one_request_leaves_nothing_to_the_next(): void
    {
        Route::get('crash', fn () => throw new LogicException)->middleware('tenant');
        $this->note($this->acme, 'acme');
        $this->note($this->globex, 'globex');

        $this->get('http://acme.app.test/notes')->assertExactJson(['acme']);
        $this->get('http://app.test/central')->assertExactJson(['CENTRAL']);
        $this->get('http://acme.app.test/crash')->assertServerError();
        $this->get('http://app.test/central')->assertExactJson(['CENTRAL']);
        $this->get('http://globex.app.test/notes')->assertExactJson(['globex']);
        $this->assertNull($this->tenancy()->current());
    }

    /** All of these run after the response has left the middleware. */
    public function test_the_tenant_is_there_until_the_end_of_the_request(): void
    {
        Route::get('late', function () {
            defer(fn () => Note::create(['text' => 'deferred']));
            dispatch(fn () => Note::create(['text' => 'after the response']))->afterResponse();
            app()->terminating(fn () => Note::create(['text' => 'terminating']));

            return response()->stream(fn () => print (Note::first()->text));
        })->middleware('tenant');
        $this->note($this->acme, 'streamed');
        $kernel = $this->app->make(Kernel::class);

        ob_start();
        $response = $kernel->handle($request = Request::create('http://acme.app.test/late'));
        $response->sendContent();
        $output = ob_get_clean();
        $kernel->terminate($request, $response);

        $this->assertSame('streamed', $output);
        $this->assertEqualsCanonicalizing(['streamed', 'deferred', 'after the response', 'terminating'], $this->notesOf($this->acme));
        $this->assertSame([], $this->strayNotes());
        $this->assertNull($this->tenancy()->current());
    }

    /** A request of globex looks into acme and postpones something there. */
    public function test_what_is_postponed_inside_run_stays_in_that_tenant(): void
    {
        config(['queue.connections.deferred' => ['driver' => 'deferred']]);
        $write = fn (string $text) => fn () => Note::create(['text' => $text]);
        $expected = ['deferred', 'after the response', 'bound'];

        Route::get('other', function () use ($write) {
            $this->acme->run(function () use ($write) {
                defer($write('deferred'));
                WriteNote::dispatchAfterResponse('after the response');
                app()->terminating($this->tenancy()->bind($write('bound')));

                if (class_exists(DeferredQueue::class)) {
                    WriteNote::dispatch('deferred queue')->onConnection('deferred');
                }
            });
            defer($write('own'));
        })->middleware('tenant');
        $this->get('http://globex.app.test/other')->assertOk();

        if (class_exists(DeferredQueue::class)) {   // not in Laravel 11
            $expected[] = 'deferred queue';
        }

        $this->assertEqualsCanonicalizing($expected, $this->notesOf($this->acme));
        $this->assertSame(['own'], $this->notesOf($this->globex));
        $this->assertSame([], $this->strayNotes());
    }

    /** Written in the wrong order on purpose: model binding and auth must still come after the tenant. */
    public function test_the_order_of_the_middleware_does_not_matter(): void
    {
        Route::get('notes/{note}', fn (Note $note) => $note->text)
            ->middleware([SubstituteBindings::class, 'tenant.member', 'auth', 'tenant']);
        $this->acme->addMember($user = User::create(['name' => 'Ann']));
        $this->note($this->acme, 'first of acme');

        $this->getJson('http://acme.app.test/notes/1')->assertUnauthorized();
        $this->actingAs($user);
        $this->getJson('http://acme.app.test/notes/1')->assertContent('first of acme');
        $this->getJson('http://acme.app.test/notes/2')->assertNotFound();
        $this->getJson('http://globex.app.test/notes/1')->assertForbidden();   // and not "not found": nothing was looked up
    }

    public function test_being_signed_in_is_not_being_a_member(): void
    {
        Route::get('home', fn () => 'home')->middleware(['tenant', 'auth', 'tenant.member']);
        Route::get('billing', fn () => 'billing')->middleware(['tenant', 'auth', 'tenant.member:owner,admin']);
        $this->acme->addMember($ann = User::create(['name' => 'Ann']), TenantRole::Admin)
            ->addMember($bob = User::create(['name' => 'Bob']));
        $this->globex->addMember($bob, TenantRole::Owner);

        $this->actingAs($ann)->get('http://acme.app.test/home')->assertOk();
        $this->get('http://acme.app.test/billing')->assertOk();
        $this->get('http://globex.app.test/home')->assertForbidden();

        $this->actingAs($bob)->get('http://acme.app.test/home')->assertOk();
        $this->get('http://acme.app.test/billing')->assertForbidden();
        $this->get('http://globex.app.test/billing')->assertOk();
    }

    /** The ids of two user tables have nothing to do with each other. */
    public function test_a_user_from_a_tenant_database_is_not_taken_for_a_central_one(): void
    {
        Route::get('home', fn () => 'home')->middleware(['tenant', 'auth', 'tenant.member']);
        $this->acme->addMember($ann = User::create(['name' => 'Ann']));
        $impostor = (new class extends \Illuminate\Foundation\Auth\User {})->forceFill(['id' => $ann->id]);

        $this->withoutExceptionHandling()->expectException(LogicException::class);
        $this->expectExceptionMessage('UsesCentralConnection');
        $this->actingAs($impostor)->get('http://acme.app.test/home');
    }

    public function test_a_session_works_in_every_tenant_of_the_user(): void
    {
        Route::post('login', function () {
            auth()->loginUsingId(request('id'));
        })->middleware(['web', 'tenant'])->withoutMiddleware('Illuminate\Foundation\Http\Middleware\ValidateCsrfToken');
        Route::get('me', fn () => auth()->user()->name)->middleware(['web', 'auth', 'tenant.member', 'tenant']);
        $user = User::create(['name' => 'Ann']);
        $this->acme->addMember($user);
        $this->tenant('initech')->addMember($user);

        $cookie = $this->post('http://acme.app.test/login', ['id' => $user->id])->assertOk()->getCookie(config('session.cookie'));
        $this->assertSame(1, DB::table('sessions')->count());

        foreach (['acme' => 200, 'initech' => 200, 'globex' => 403] as $subdomain => $status) {
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $this->withCookie($cookie->getName(), $cookie->getValue())->get("http://$subdomain.app.test/me")->assertStatus($status);
        }
    }
}
