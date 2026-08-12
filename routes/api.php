<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ProductContractController;
use App\Http\Controllers\RoleController;
use App\Http\Middleware\EnsureEthiopiaScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/v1/product-contract', ProductContractController::class)->name('product-contract');

Route::middleware(['auth:sanctum', EnsureEthiopiaScope::class])->prefix('v1')->group(function () {
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::post('/roles/{roleAssignment}/delegate', [RoleController::class, 'delegate'])->name('roles.delegate');
    Route::post('/roles/{roleAssignment}/expire', [RoleController::class, 'expire'])->name('roles.expire');
    Route::post('/roles/{roleAssignment}/revoke', [RoleController::class, 'revoke'])->name('roles.revoke');
    Route::post('/approvals/check', [ApprovalController::class, 'check'])->name('approvals.check');
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
