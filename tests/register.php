<?php

/*
 * One web server of several, started by RaceTest:
 *
 *     php register.php <directory> <start time> <subdomain>
 */

use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use OakStack\Tenancy\Providers\TenantServiceProvider;
use OakStack\Tenancy\Provisioner;
use OakStack\Tenancy\Tests\TestCase;
use Orchestra\Testbench\Foundation\Application;

error_reporting(E_ALL & ~E_DEPRECATED);   // the parent compares what is printed

require __DIR__.'/../vendor/autoload.php';

[, $directory, $start, $subdomain] = $argv;

/** First in the list, because the package notes while booting which connection is the central one. */
class Settings extends ServiceProvider
{
    public function register(): void
    {
        TestCase::environment($this->app, $GLOBALS['directory']);
    }
}

$app = Application::create(options: ['extra' => ['providers' => [Settings::class, TenantServiceProvider::class]]]);

time_sleep_until((float) $start);

try {
    echo $app->make(Provisioner::class)->create(['name' => $subdomain, 'subdomain' => $subdomain])->status->value;
} catch (ValidationException) {
    echo 'taken';
}
