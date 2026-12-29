<?php

use App\Http\Controllers\LiveSummaryController;
use Illuminate\Support\Facades\Route;

Route::get('/live/summary', LiveSummaryController::class)
    ->middleware(['auth:web', 'auth.session'])->name('routing.live.summary');
