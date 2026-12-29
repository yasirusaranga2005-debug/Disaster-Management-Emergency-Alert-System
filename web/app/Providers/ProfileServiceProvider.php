<?php

namespace App\Providers;

use App\Models\User;
use App\Services\ProfileSessions;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ProfileServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/my-profile.php'));

        // Cover a login even if its redirect has not yet reached auth.session.
        Event::listen(Login::class, static function (Login $event) {
            if ($event->guard !== 'web' || !$event->user instanceof User || !request()->hasSession()) return;
            request()->session()->forget('profile.change');
            request()->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($event->user->getAuthPassword()));
        });
        Event::listen(RequestHandled::class, static function (RequestHandled $event) {
            $r = $event->request;
            if (!$r->hasSession() || !$r->route() || $event->response->getStatusCode() >= 400) return;
            if (!$r->routeIs('login.store') && !in_array('auth.session', $r->route()->gatherMiddleware(), true)) return;
            $user = $r->user();
            if ($user instanceof User && $user->active) ProfileSessions::record($r, $user);
        });
        Event::listen(Logout::class, static function (Logout $event) {
            if ($event->guard === 'web' && $event->user instanceof User && request()->hasSession()) {
                ProfileSessions::record(request(), $event->user, true);
                request()->session()->forget('profile.change');
            }
        });
    }
}
