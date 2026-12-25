<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use OakStack\Tenancy\Models\Tenant;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->string('name', 200);
            $table->string('subdomain', 63)->unique();
            $table->string('database_name', 100)->unique();
            $table->string('status', 20);
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::create('tenant_users', function (Blueprint $table) {
            $user = Tenant::userModel();

            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignIdFor($user, 'user_id')->constrained((new $user)->getTable())->cascadeOnDelete();
            $table->string('role', 20);
            $table->timestamps();
            $table->primary(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_users');
        Schema::dropIfExists('tenants');
    }
};
