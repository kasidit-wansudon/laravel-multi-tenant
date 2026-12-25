# laravel-multi-tenant

One Laravel application, many customers, and a separate database for each of them. The tenant is found by
subdomain or by the header `X-Tenant-ID`, and from then on queries, cache and queued jobs belong to it.

```
https://acme.example.com/notes
   │
   ├─ "tenant" middleware    looks up acme in the central database
   ├─ default connection     → tenant_7d1b…, the database of acme
   ├─ cache keys             → tenant:7d1b…:<key>
   ├─ queued jobs            carry the tenant with them
   │
   └─ Note::all()            no change in your models or controllers
```

Switching a connection is the easy part. This package is mostly about what goes wrong afterwards, see
[what is guarded](#what-is-guarded).

## See it run

```bash
git clone https://github.com/kasidit-wansudon/laravel-multi-tenant && cd laravel-multi-tenant
composer install
php examples/notes.php                          # creates two companies with an SQLite file each
php -S 127.0.0.1:8000 examples/notes.php
```

```bash
curl http://acme.localhost:8000/notes
curl http://globex.localhost:8000/notes
curl -d text="Order more tea" http://acme.localhost:8000/notes
```

## Install

Laravel 11.36 or newer, 12 or 13, with PHP 8.2+. MySQL, PostgreSQL or SQLite. Not on Packagist:

```bash
composer config repositories.tenancy vcs https://github.com/kasidit-wansudon/laravel-multi-tenant
composer require kasidit-wansudon/laravel-multi-tenant:dev-main
php artisan vendor:publish --tag=tenancy-config
php artisan migrate
```

1. Set `TENANCY_DOMAIN=example.com` in `.env`.
2. Put the migrations of the tenant databases into `database/migrations/tenant`. What stays in
   `database/migrations` is for the central database.
3. Users live in the central database and can belong to several tenants. Tell the model:

   ```php
   class User extends Authenticatable
   {
       use \OakStack\Tenancy\Concerns\UsesCentralConnection;
   }
   ```

4. Create a tenant and protect your routes:

   ```bash
   php artisan tenant:create --name="ACME Corp" --subdomain=acme --owner=1
   ```

   ```php
   Route::middleware(['web', 'tenant', 'auth', 'tenant.member'])->group(function () {
       Route::resource('notes', NoteController::class);
       Route::get('billing', Billing::class)->middleware('tenant.member:owner,admin');
   });
   ```

`tenant` only finds out who is meant. The host and the header can be typed by anybody, so whatever is not
public needs `tenant.member` as well. The order in which you list them does not matter.

The header is for clients that have no subdomain, for example on `api.example.com`. If host and header name
two different tenants, the answer is 400.

## In code

```php
use OakStack\Tenancy\Models\Tenant;
use OakStack\Tenancy\TenantManager;
use OakStack\Tenancy\TenantRole;

$acme = Tenant::named('acme');                       // by subdomain or uuid
$acme->run(fn () => Note::count());                  // inside, and back again
$acme->addMember($user, TenantRole::Admin);

$tenancy = app(TenantManager::class);
$tenancy->current();                                 // ?Tenant
$tenancy->central(fn () => ...);                     // outside of any tenant, from within one
app()->terminating($tenancy->bind(fn () => ...));    // later, but in the tenant of now
```

Relations between the two sides work: `$user->notes()` of a central user reads and writes the notes of the
active tenant. A related model lives in the tenant database unless it uses `UsesCentralConnection` too, and
that includes `$user->notifications()`. Joins cannot cross the border, so no `whereHas('notes')` on users.

For a table that all tenants share, keep it in the central database, give it a `tenant_id` and use
`BelongsToTenant`:

```php
class Invoice extends Model
{
    use \OakStack\Tenancy\Concerns\BelongsToTenant;
}

$acme->run(fn () => Invoice::all());   // those of acme
Invoice::all();                        // NoTenant, not "everything"
Invoice::ofAllTenants()->sum('total'); // if everything is what you want
```

## Commands

```bash
php artisan tenant:create --name="ACME Corp" --subdomain=acme [--owner=1]
php artisan tenant:migrate [--tenant=acme]
php artisan tenant:seed --tenant=acme --class=DemoSeeder
php artisan tenant:list
```

`tenant:migrate` goes on with the others if one tenant fails, names the failed ones and exits with an error.
If `tenant:create` was killed half way, the tenant stays `pending` and `tenant:migrate --tenant=…` finishes it.

## HTTP API

| Method | Path | Who |
|---|---|---|
| POST | `/api/tenants` with `name`, `subdomain`, `settings` | gate `createTenants`; becomes the owner |
| GET | `/api/tenants/{uuid}` | members |
| PUT | `/api/tenants/{uuid}` with `name`, `settings` | owner, admin |
| DELETE | `/api/tenants/{uuid}` | owner |
| POST | `/api/tenants/{uuid}/suspend`, `/resume` | gate `manageTenants` |

Define the two gates in your application; until then they refuse everybody. `manageTenants` is for the
operator and opens all the rows below the first. Creating a tenant runs its migrations within the request.

The middleware is `['api', 'auth']`, which asks your default guard. A new Laravel application has only the
session guard, and the `api` group starts no session: set `['api', 'auth:sanctum']` for tokens or
`['web', 'auth']` for a page of your own.

The address of a suspended tenant answers 403. That of a cancelled one answers 404 for good, but nothing is
deleted: the database stays, and the subdomain is not given away, so that old links do not lead to another
customer.

## What is guarded

- **A record cannot change sides.** Every tenant has a connection name of its own, and a model remembers
  it. Saved while another tenant is active, note 1 of acme still goes to acme.
- **What is carried outside breaks loudly.** A query, cursor or model that is used after its tenant was left
  throws "connection not configured".
- **`DB_URL` does not win.** Laravel prefers the database name in it, which would send every tenant to the
  central database without a word. The same goes for names in `read` and `write`.
- **Objects that were built earlier follow.** The cache adds the tenant to a key when it is used, so the rate
  limiter or an injected cache does not remember the tenant of before. `Cache::flush()` inside a tenant
  throws, because it would empty the cache of all.
- **The end of the request counts, not the response.** Streamed downloads, `defer()` and
  `dispatchAfterResponse()` still run in the tenant. Postponed inside `$acme->run(...)`, they run in acme,
  whoever is active at the end.
- **`$acme->run(fn () => SendInvoice::dispatch())` queues for acme.** The object `dispatch()` returns would
  normally queue the job later, outside. A list of them is fine too.
- **Jobs of a cancelled tenant fail**, and their `failed()` method still runs in the database of that tenant.
- **Model binding and `auth` come after the tenant**, however the route is written.
- **A lost database is an error.** `migrate --force` would create an empty one and report success.

## Limits

- Not separated: files and storage disks, `Redis::` used directly, broadcasting channels, logs. Use
  `current()->uuid` in your paths and names.
- `Concurrency::run()` and the queue connection `background` start a new PHP process, which does not know the
  tenant and works in the central database. Open it there: `Tenant::named($uuid)->run(...)`.
- Sanctum looks for its tokens in the active database. If users are to call tenant routes with a token, give
  Sanctum a `PersonalAccessToken` of your own that uses `UsesCentralConnection`.
- `BelongsToTenant` guards Eloquent models. `DB::table()`, `insert()`, `upsert()` and the validation rules
  `unique` and `exists` do not know about it.
- User accounts inside the tenant databases are not supported. A session would then mean user 5 of whatever
  tenant it is sent to; `tenant.member` refuses such a user.
- All tenants are on the server of the template connection. Foreign keys cannot point from a tenant database
  to the central one.
- Every request reads the tenant with one query and opens one more database connection.
- Cache tags work with every store, but on Redis tagged entries without a lifetime are never cleaned up
  after a tag was flushed. `cache:clear --locks` is not available.
- Written for one request per process, as with PHP-FPM, and for queue workers. Not tested with Octane.
- There are no plans, trials or custom domains.

## Tests

```bash
composer install
composer test
```

The test application has a `notes` table in the central database too, with a row that says `CENTRAL`, so a
fallback to the wrong database cannot pass unnoticed. SQLite files are the default. For a server, with Redis as
a cache store:

```bash
TEST_DB=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=tenancy_test DB_USERNAME=root DB_PASSWORD= \
REDIS_PORT=6379 composer test
```

**It drops all tables of that database, creates and drops databases called `tenant_…`, and empties Redis
database 1.**

What was run:

| PHP | Laravel | Database |
|---|---|---|
| 8.2 | 11.36.0, 12.78 | SQLite, MySQL 8.4 with Redis |
| 8.3 | 11.36.0, 13.49 | SQLite, MySQL 8.4 with Redis |
| 8.4, 8.5 | 11.36 and the newest 11, 12 and 13 | SQLite, some also PostgreSQL 14 and MySQL 9.6 with Redis |

To repeat a run with the oldest Laravel:

```bash
composer update --with laravel/framework:11.36.0 --with symfony/console:~7.3.0
composer test
```

The second limit is for Laravel itself: releases this old cannot run their commands with Symfony Console 7.4.

## License

[MIT](LICENSE)
