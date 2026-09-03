<?php

use App\Http\Controllers\Api\V1\IndicatorController;
use App\Http\Controllers\Api\V1\SourceSubmissionController;
use App\Http\Controllers\ProductContractController;
use App\Http\Middleware\EnsureCountryScope;
use App\Http\Middleware\EnsureInstanceConfigured;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/v1/product-contract', ProductContractController::class)
    ->middleware(EnsureInstanceConfigured::class)
    ->name('product-contract');

Route::post('/v1/source-submissions', SourceSubmissionController::class)
    ->middleware(['auth:sanctum', EnsureInstanceConfigured::class, EnsureCountryScope::class, 'throttle:60,1'])
    ->name('source-submissions.store');

Route::get('/v1/indicators', IndicatorController::class)
    ->middleware([EnsureInstanceConfigured::class, 'throttle:indicator-api'])
    ->name('api.v1.indicators');

Route::get('/v1/indicators.csv', IndicatorController::class)
    ->middleware([EnsureInstanceConfigured::class, 'throttle:indicator-api'])
    ->name('api.v1.indicators.csv');
Route::get('/v1/indicators.sdmx-csv', [IndicatorController::class, 'sdmx'])
    ->middleware([EnsureInstanceConfigured::class, 'throttle:indicator-api'])
    ->name('api.v1.indicators.sdmx');

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
