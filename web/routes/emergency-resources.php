<?php

use App\Http\Controllers\EmergencyResourceController;
use Illuminate\Support\Facades\Route;

Route::prefix('emergency-resources')->middleware(['auth','auth.session'])
    ->controller(EmergencyResourceController::class)->group(function () {
        Route::get('/', 'index')->name('routing.resources');
        Route::get('/updates', 'updates')->name('routing.resources.updates');
        Route::post('/suggest', 'suggest')->middleware('throttle:12,1,resource-route')->name('routing.resources.suggest');
        Route::get('/manage', 'manage')->name('routing.resources.manage');
        Route::post('/save', 'save')->middleware('throttle:30,1,resource-save')->name('routing.resources.save');
        Route::post('/deactivate', 'deactivate')->middleware('throttle:30,1,resource-save')->name('routing.resources.deactivate');
        Route::post('/places', 'places')->middleware('throttle:8,1,resource-places')->name('routing.resources.places');
        Route::post('/demo', 'demo')->middleware('throttle:5,1,resource-demo')->name('routing.resources.demo');
    });
