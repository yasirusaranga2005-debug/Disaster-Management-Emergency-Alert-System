<?php

use App\Http\Controllers\MonitoringController;
use Illuminate\Support\Facades\Route;

// Empty response for the scheduled HTTP probe. This endpoint never exposes database or account data.
Route::get('/monitoring/pulse', [MonitoringController::class, 'pulse'])->name('routing.monitor.pulse');

Route::middleware(['web','auth','auth.session'])->controller(MonitoringController::class)
    ->group(function () {
        Route::get('/admin/monitoring', 'index')->name('routing.monitor');
        Route::get('/admin/monitoring/updates', 'updates')->name('routing.monitor.updates');
    });
