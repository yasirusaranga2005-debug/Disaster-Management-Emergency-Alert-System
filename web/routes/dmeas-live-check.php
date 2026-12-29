<?php

use App\Http\Controllers\PrivateLiveCheckController;
use Illuminate\Support\Facades\Route;

if (app()->environment('local','testing')) {
    Route::middleware(['auth:web','auth.session'])->group(function () {
        Route::get('/live-check',[PrivateLiveCheckController::class,'show'])->name('dmeas.live.check');
        Route::post('/live-check/probe',[PrivateLiveCheckController::class,'probe'])
            ->middleware('throttle:10,1,live-probe')->name('dmeas.live.probe');
    });
}
