<?php

use App\Http\Controllers\ProductContractController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/v1/product-contract', ProductContractController::class)->name('product-contract');

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
