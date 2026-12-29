<?php

use App\Http\Controllers\ResponseTrackingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth','auth.session'])->prefix('response-tracking')
    ->name('routing.')->controller(ResponseTrackingController::class)->group(function () {
        Route::get('/', 'index')->name('tracking');
        Route::get('updates', 'updates')->name('tracking.updates');
        foreach (['point','stop','publication'] as $action) {
            Route::post('{assignment}/'.$action, $action)->where('assignment','[1-9][0-9]{0,17}')
                ->middleware('throttle:30,1,tracking-'.$action)->name('tracking.'.$action);
        }
    });
