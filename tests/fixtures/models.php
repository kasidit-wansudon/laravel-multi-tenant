<?php

namespace OakStack\Tenancy\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use OakStack\Tenancy\Concerns\BelongsToTenant;
use OakStack\Tenancy\Concerns\UsesCentralConnection;

class User extends Authenticatable
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $guarded = [];
}

/** Lives in the database of every tenant. */
class Note extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}

/** Lives in the central database, with a tenant_id. */
class Invoice extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = [];
}

class NoteSeeder extends Seeder
{
    public function run(): void
    {
        Note::create(['text' => 'seeded']);
    }
}
