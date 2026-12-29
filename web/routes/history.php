<?php

use App\Http\Controllers\IncidentHistoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth','auth.session'])->prefix('officer/history')
    ->controller(IncidentHistoryController::class)->name('routing.history.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{reference}', 'show')->where('reference','DMEAS-[0-9A-Z]{26}')->name('show');
        Route::post('/{reference}/corrections', 'store')->where('reference','DMEAS-[0-9A-Z]{26}')
            ->middleware('throttle:20,1,corrections')->name('store');
    });
