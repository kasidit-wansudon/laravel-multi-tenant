# laravel-multi-tenant

Multi-tenancy for Laravel SaaS apps. Subdomain-based tenant identification with per-tenant database isolation.

[![Laravel](https://img.shields.io/badge/Laravel-11-red)](https://laravel.com)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

## Features

- Tenant identification via subdomain or `X-Tenant-ID` header
- Per-tenant database (full DB isolation)
- Central database for tenant registry
- Automatic DB connection switching per request
- `tenant:create`, `tenant:migrate`, `tenant:seed` Artisan commands
- Global Eloquent scope (auto-filter by tenant)
- Cache isolation per tenant

## Architecture

```
Request → IdentifyTenant Middleware
             → Resolve tenant from subdomain
             → Switch DB connection
             → Request continues on tenant DB
```

## Database Schema (Central DB)

```sql
CREATE TABLE tenants (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    uuid            CHAR(36)     NOT NULL UNIQUE,
    name            VARCHAR(200) NOT NULL,
    subdomain       VARCHAR(100) NOT NULL UNIQUE,
    database_name   VARCHAR(100) NOT NULL UNIQUE,
    plan            ENUM('free','starter','pro','enterprise') NOT NULL DEFAULT 'free',
    status          ENUM('active','suspended','cancelled') NOT NULL DEFAULT 'active',
    settings        JSON,
    trial_ends_at   DATETIME,
    created_at      DATETIME,
    updated_at      DATETIME,
    INDEX idx_subdomain (subdomain)
) ENGINE=InnoDB;

CREATE TABLE tenant_users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id       INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    role            ENUM('owner','admin','member') NOT NULL DEFAULT 'member',
    created_at      DATETIME,
    UNIQUE KEY uq_tenant_user (tenant_id, user_id),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
```

## API Reference

| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/api/tenants` | Register new tenant |
| GET | `/api/tenants/{uuid}` | Get tenant info |
| PUT | `/api/tenants/{uuid}` | Update settings |
| DELETE | `/api/tenants/{uuid}` | Cancel tenant |
| POST | `/api/tenants/{uuid}/suspend` | Suspend tenant |

## Artisan Commands

```bash
# Create new tenant + database
php artisan tenant:create --name="ACME Corp" --subdomain="acme"

# Run migrations on all tenant DBs
php artisan tenant:migrate

# Run migrations on specific tenant
php artisan tenant:migrate --tenant=acme

# Run seeder on tenant
php artisan tenant:seed --tenant=acme --class=DemoSeeder

# List all tenants
php artisan tenant:list
```

## Project Structure

```
laravel-multi-tenant/
├── src/
│   ├── Models/Tenant.php
│   ├── Middleware/IdentifyTenant.php
│   ├── TenantManager.php
│   ├── Scopes/TenantScope.php
│   ├── Commands/
│   └── Providers/TenantServiceProvider.php
├── config/tenancy.php
└── database/migrations/
```

## Related Projects

- [laravel-permission-rbac](https://github.com/kasidit-wansudon/laravel-permission-rbac)
- [laravel-api-scaffold](https://github.com/kasidit-wansudon/laravel-api-scaffold)

## License

MIT
