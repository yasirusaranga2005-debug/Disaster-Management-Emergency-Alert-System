<?php

use App\Http\Controllers\AnalyticsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'auth.session'])->prefix('analytics')
    ->controller(AnalyticsController::class)->group(function () {
        Route::get('/', 'index')->name('routing.analytics');
        Route::get('/updates', 'updates')->name('routing.analytics.updates');
        Route::get('/export.csv', 'export')->name('routing.analytics.csv');
    });
