<?php

use App\Http\Controllers\CommunicationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth','auth.session'])->prefix('messages')
    ->controller(CommunicationController::class)->group(function () {
        Route::get('/', 'index')->name('routing.messages');
        Route::get('/updates', 'updates')->name('routing.messages.updates');
        Route::get('/unread', 'unread')->name('routing.messages.unread');
        Route::post('/send', 'send')->middleware('throttle:30,1,cm-send')->name('routing.messages.send');
        Route::post('/read', 'read')->middleware('throttle:60,1,cm-read')->name('routing.messages.read');
    });
