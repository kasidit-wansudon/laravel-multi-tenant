<?php

use Illuminate\Support\Facades\Route;
use OakStack\Tenancy\Http\TenantController;

Route::post('tenants', [TenantController::class, 'store']);

Route::whereUuid('uuid')->group(function () {
    Route::get('tenants/{uuid}', [TenantController::class, 'show']);
    Route::put('tenants/{uuid}', [TenantController::class, 'update']);
    Route::delete('tenants/{uuid}', [TenantController::class, 'cancel']);
    Route::post('tenants/{uuid}/suspend', [TenantController::class, 'suspend']);
    Route::post('tenants/{uuid}/resume', [TenantController::class, 'resume']);
});
