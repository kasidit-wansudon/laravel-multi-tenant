<?php

return [

    // acme.example.com is the tenant "acme" if this is example.com. No scheme and no port.
    'central_domain' => env('TENANCY_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),

    // The header for clients without a subdomain, holding the uuid of the tenant. Null switches it off.
    'header' => 'X-Tenant-ID',

    // Nobody can register these.
    'reserved_subdomains' => ['www', 'api', 'app', 'admin', 'mail', 'static', 'status'],

    // The connection of the central database. Null takes the default connection.
    'central_connection' => null,

    // Tenants get a copy of this connection with another database name. Null takes the central one.
    // Its user must be allowed to create databases.
    'template_connection' => null,

    // A tenant database is called prefix + uuid.
    'database_prefix' => 'tenant_',

    // Where the files are if the template is an SQLite connection.
    'sqlite_directory' => database_path('tenants'),

    // The migrations of the tenant databases. `php artisan migrate` does not look into subfolders,
    // so they stay out of the central database.
    'migrations' => database_path('migrations/tenant'),

    'api' => [
        'enabled' => true,
        'prefix' => 'api',
        'middleware' => ['api', 'auth'],
    ],

];
