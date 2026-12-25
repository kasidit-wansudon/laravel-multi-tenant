<?php

namespace OakStack\Tenancy\Models;

use Closure;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use OakStack\Tenancy\Concerns\UsesCentralConnection;
use OakStack\Tenancy\Exceptions\TenantNotFound;
use OakStack\Tenancy\TenantManager;
use OakStack\Tenancy\TenantRole;
use OakStack\Tenancy\TenantStatus;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $subdomain
 * @property string $database_name
 * @property string $connection_name
 * @property TenantStatus $status
 * @property array|null $settings
 */
class Tenant extends Model
{
    use UsesCentralConnection;

    protected $fillable = ['name', 'subdomain', 'settings'];

    protected $casts = ['status' => TenantStatus::class, 'settings' => 'array'];

    protected static function booted(): void
    {
        static::creating(function (self $tenant) {
            $tenant->uuid ??= (string) Str::uuid();
            $tenant->status ??= TenantStatus::Pending;

            // Made from the uuid and not from the subdomain: nothing a customer typed ends up in SQL,
            // and a name that is used a second time does not lead to the old database.
            $tenant->database_name ??= config('tenancy.database_prefix').str_replace('-', '', $tenant->uuid);
        });
    }

    /** By subdomain or uuid. */
    public static function named(string $name): self
    {
        return static::firstWhere(Str::isUuid($name) ? 'uuid' : 'subdomain', strtolower($name)) ?? throw new TenantNotFound($name);
    }

    public function run(Closure $do): mixed
    {
        return app(TenantManager::class)->run($this, $do);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(self::userModel(), 'tenant_users', 'tenant_id', 'user_id')->withPivot('role')->withTimestamps();
    }

    public function addMember(Model $user, TenantRole $role = TenantRole::Member): static
    {
        $this->members()->syncWithoutDetaching([$user->getKey() => ['role' => $role->value]]);

        return $this;
    }

    public function roleOf(Model $user): ?TenantRole
    {
        $role = $this->members()->newPivotQuery()->where('user_id', $user->getKey())->value('role');

        return $role ? TenantRole::from($role) : null;
    }

    /** @return class-string<Model> */
    public static function userModel(): string
    {
        return config('auth.providers.users.model');
    }

    protected function connectionName(): Attribute
    {
        return Attribute::get(fn () => "tenant-{$this->uuid}");
    }
}
