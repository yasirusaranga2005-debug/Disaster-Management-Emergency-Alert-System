<?php

use App\Http\Controllers\ResponseTeamController;
use App\Http\Controllers\TeamAssignmentController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ResponseProgressController;

Route::middleware(['auth','auth.session'])->name('routing.')->group(function () {
    Route::get('/admin/teams', [ResponseTeamController::class,'index'])->name('teams');
    Route::post('/admin/teams', [ResponseTeamController::class,'save'])
        ->middleware('throttle:30,1,teams')->name('teams.save');

    Route::get('/officer/assignments', [TeamAssignmentController::class,'index'])->name('assignments');
    Route::post('/officer/referrals/{referral}/assign', [TeamAssignmentController::class,'assign'])
        ->whereNumber('referral')->middleware('throttle:30,1,assign')->name('assign');
    Route::post('/assignments/{assignment}/release', [TeamAssignmentController::class,'release'])
        ->whereNumber('assignment')->middleware('throttle:30,1,release')->name('release');

    Route::get('/responder/assignments', [TeamAssignmentController::class,'mine'])->name('mine');
    Route::post('/responder/assignments/{assignment}/progress', [ResponseProgressController::class,'advance'])
        ->whereNumber('assignment')->middleware('throttle:30,1,progress')->name('progress');
    Route::post('/officer/verifications/{verification}/situation', [ResponseProgressController::class,'situation'])
        ->whereNumber('verification')->middleware('throttle:30,1,situation')->name('situation');

    Route::get('/officer/inbox', [\App\Http\Controllers\AuthorityInboxController::class, 'index'])
        ->name('inbox');
    Route::post('/officer/inbox/{referral}/receipt', [\App\Http\Controllers\AuthorityInboxController::class, 'acknowledge'])
        ->where('referral', '[1-9][0-9]{0,17}')->middleware('throttle:30,1,receipts')->name('receipt');
});