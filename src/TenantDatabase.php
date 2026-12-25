<?php

namespace OakStack\Tenancy;

use Illuminate\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\File;
use LogicException;
use OakStack\Tenancy\Models\Tenant;

/**
 * The connection and the database of one tenant.
 *
 * Every tenant has a connection name of its own. A model remembers the name of the connection it came
 * from, so a record of one tenant can never be saved into the database of another, which would happen
 * if a single connection called "tenant" were pointed to one database after the other.
 */
class TenantDatabase
{
    public function __construct(private DatabaseManager $db, private Config $config, private string $central) {}

    public function connect(Tenant $tenant): void
    {
        if (! $this->config->has("database.connections.{$tenant->connection_name}")) {
            $this->config->set("database.connections.{$tenant->connection_name}", $this->configFor($tenant));
        }
    }

    public function disconnect(Tenant $tenant): void
    {
        $this->db->purge($tenant->connection_name);
        $this->config->set('database.connections', Arr::except($this->config->get('database.connections'), $tenant->connection_name));
    }

    public function create(Tenant $tenant): void
    {
        $name = $this->locationOf($tenant);

        if ($this->driver() === 'sqlite') {
            File::ensureDirectoryExists(dirname($name));
        } elseif ($this->db->connection($this->central)->transactionLevel() > 0) {
            // MySQL would commit it silently, PostgreSQL refuses.
            throw new LogicException('A database cannot be created inside a transaction.');
        }

        $this->server()->createDatabase($name);
    }

    public function drop(Tenant $tenant): void
    {
        $this->server()->dropDatabaseIfExists($this->locationOf($tenant));
    }

    private function configFor(Tenant $tenant): array
    {
        $config = $this->template();
        $config['database'] = $this->locationOf($tenant);

        // Settings for read replicas can name a database as well, and theirs would win.
        foreach (['read', 'write'] as $part) {
            if (isset($config[$part])) {
                $config[$part] = isset($config[$part][0])
                    ? array_map(fn (array $host) => Arr::except($host, 'database'), $config[$part])
                    : Arr::except($config[$part], 'database');
            }
        }

        return $config;
    }

    /** With DB_URL taken apart: left as it is, it would overrule the database name we set. */
    private function template(): array
    {
        return (new ConfigurationUrlParser)->parseConfiguration(
            $this->config->get('database.connections.'.$this->templateName())
        );
    }

    private function templateName(): string
    {
        return $this->config->get('tenancy.template_connection') ?? $this->central;
    }

    private function driver(): string
    {
        return $this->template()['driver'];
    }

    private function locationOf(Tenant $tenant): string
    {
        return $this->driver() === 'sqlite'
            ? $this->config->get('tenancy.sqlite_directory')."/{$tenant->database_name}.sqlite"
            : $tenant->database_name;
    }

    /** The connection that may create databases. */
    private function server(): Builder
    {
        return $this->db->connection($this->templateName())->getSchemaBuilder();
    }
}
