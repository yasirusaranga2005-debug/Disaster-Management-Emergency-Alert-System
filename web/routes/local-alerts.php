<?php

use App\Http\Controllers\LocalAlertController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'auth.session'])->prefix('alerts')->name('alerts.')
    ->controller(LocalAlertController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/updates', 'updates')->name('updates');
        Route::post('/location', 'save')->middleware('throttle:20,1,alert-point')->name('save');
        Route::post('/stop', 'stop')->middleware('throttle:20,1,alert-stop')->name('stop');
        Route::post('/{verification}/read', 'read')->where('verification', '[1-9][0-9]{0,17}')
            ->middleware('throttle:60,1,alert-read')->name('read');
    });