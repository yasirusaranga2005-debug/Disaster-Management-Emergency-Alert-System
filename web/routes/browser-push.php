<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\BrowserPushController;

Route::middleware(['web','auth','auth.session'])->prefix('alerts/push')->name('alerts.push.')
    ->controller(BrowserPushController::class)->group(function () {
        Route::get('/', 'state')->name('state');
        Route::post('/subscribe','subscribe')->middleware('throttle:10,1,push-enable')->name('subscribe');
        Route::post('/stop','stop')->middleware('throttle:15,1,push-stop')->name('stop');
        Route::post('/test','probe')->middleware('throttle:3,1,push-test')->name('test');
    });
