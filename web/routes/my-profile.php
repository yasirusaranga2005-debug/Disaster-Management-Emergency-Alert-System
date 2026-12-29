<?php

use App\Http\Controllers\MyProfileController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web','auth','auth.session'])->controller(MyProfileController::class)
    ->prefix('my-profile')->group(function () {
        Route::get('/', 'show')->name('routing.profile');
        Route::get('security', 'show')->name('routing.profile.security');
        Route::get('photo', 'photo')->name('routing.profile.photo');
        Route::post('details', 'details')->middleware('throttle:15,1,profile-details')->name('routing.profile.details');
        Route::post('photo', 'upload')->middleware('throttle:8,1,profile-photo')->name('routing.profile.upload');
        Route::post('photo/remove', 'remove')->middleware('throttle:8,1,profile-remove')->name('routing.profile.remove');
        Route::post('password', 'password')->middleware('throttle:5,5,profile-pass')->name('routing.profile.password');
        Route::post('devices', 'devices')->middleware('throttle:5,5,profile-devices')->name('routing.profile.devices');
        Route::post('email', 'email')->middleware('throttle:3,10,profile-email')->name('routing.profile.email');
        Route::post('email/confirm', 'confirm')->middleware('throttle:5,10,profile-confirm')->name('routing.profile.confirm');
        Route::post('email/cancel', 'cancel')->middleware('throttle:10,1,profile-cancel')->name('routing.profile.cancel');
    });
