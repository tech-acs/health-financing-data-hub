<?php

use App\Http\Middleware\EnsureEthiopiaScope;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    EnsureEthiopiaScope::class,
])->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');

    Route::get('/design-system', function () {
        return view('design-system');
    })->name('design-system');

    Route::get('/sources', function () {
        return view('sources.index');
    })->name('sources.index');

    Route::get('/administration/roles', function () {
        abort_unless(auth()->user()?->hasRole('instance-administrator') && auth()->user()->hasPermissionTo('manage roles'), 403);

        return view('administration.roles');
    })->name('administration.roles');

    Route::get('/workspace/{section}', function (string $section) {
        return view('placeholder', ['title' => str($section)->replace('-', ' ')->title()]);
    })->where('section', 'scorecard|statistical-accounts|indicators|cross-walks|releases|governance|simulator|administration')->name('hub.placeholder');
});
