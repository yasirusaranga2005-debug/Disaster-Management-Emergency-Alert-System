<?php

use App\Http\Controllers\IncidentMapController;
use Illuminate\Support\Facades\Route;

// The shared layout recognises routing.* as signed-in pages.
Route::middleware(['auth', 'auth.session'])->prefix('incident-map')
    ->controller(IncidentMapController::class)->group(function () {
        Route::get('/', 'index')->name('routing.map');
        Route::get('/updates', 'updates')->name('routing.map.updates');
    });
