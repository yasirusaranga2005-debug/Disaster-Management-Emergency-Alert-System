<?php

use App\Http\Controllers\CatalogueController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth','auth.session'])->prefix('admin/catalogue')
    ->name('routing.catalogue.')->controller(CatalogueController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{kind}/{id}', 'show')->whereIn('kind',['district','category'])->whereNumber('id')->name('show');
        Route::post('{kind}', 'save')->whereIn('kind',['district','category'])
            ->middleware('throttle:30,1,catalogue')->name('save');
    });
