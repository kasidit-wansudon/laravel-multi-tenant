<?php

/*
 * A notebook for several companies in one file. Every company has its own SQLite database in
 * examples/data. Set it up, then serve it with the same file:
 *
 *     php examples/notes.php
 *     php -S 127.0.0.1:8000 examples/notes.php
 *
 *     curl http://acme.localhost:8000/notes
 *     curl http://globex.localhost:8000/notes
 *     curl -d text="Order more tea" http://acme.localhost:8000/notes
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\Providers\TenantServiceProvider;
use OakStack\Tenancy\TenantManager;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

class Note extends Model
{
    public $timestamps = false;

    protected $fillable = ['text'];
}

class NotebookServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        File::ensureDirectoryExists(__DIR__.'/data');
        touch(__DIR__.'/data/central.sqlite');

        config([
            'auth.providers.users.model' => User::class,
            'cache.default' => 'file',
            'cache.stores.file.path' => __DIR__.'/data/cache',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => __DIR__.'/data/central.sqlite',
            'tenancy.central_domain' => 'localhost',
            'tenancy.migrations' => __DIR__.'/migrations',
            'tenancy.sqlite_directory' => __DIR__.'/data/tenants',
        ]);
    }

    public function boot(): void
    {
        Route::middleware('tenant')->group(function () {
            Route::get('notes', fn () => [
                'company' => app(TenantManager::class)->current()->name,
                'notes' => Note::pluck('text'),
                'reads' => tap(cache()->get('reads', 0) + 1, fn ($reads) => cache()->forever('reads', $reads)),
            ]);
            Route::post('notes', fn (Request $request) => Note::create($request->validate(['text' => 'required|string|max:255'])));
        });
    }
}

if (PHP_SAPI === 'cli') {
    (new Filesystem)->deleteDirectory(__DIR__.'/data');
}

$app = Application::create(options: ['extra' => ['providers' => [NotebookServiceProvider::class, TenantServiceProvider::class]]]);

if (PHP_SAPI !== 'cli') {
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request = Request::capture())->send();
    $kernel->terminate($request, $response);

    return;
}

Schema::create('users', function (Blueprint $table) {
    $table->id();
    $table->string('name');
});
Artisan::call('migrate', ['--force' => true]);

foreach (['acme' => 'ACME Corp', 'globex' => 'Globex Corporation'] as $subdomain => $name) {
    Artisan::call('tenant:create', ['--name' => $name, '--subdomain' => $subdomain]);
}

Tenant::named('acme')->run(fn () => Note::create(['text' => 'The recipe is in the safe']));
Tenant::named('globex')->run(fn () => Note::create(['text' => 'Buy ACME']));

Artisan::call('tenant:list');
echo Artisan::output();
