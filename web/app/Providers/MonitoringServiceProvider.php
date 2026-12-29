<?php

namespace App\Providers;

use App\Console\Commands\MonitorSystem;
use App\Models\User;
use App\Services\MonitoringLog as Log;
use Illuminate\Auth\Events\{Login, Logout, Failed, Verified, PasswordReset};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class MonitoringServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/monitoring.php'));
        if ($this->app->runningInConsole()) {
            $this->commands([MonitorSystem::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('dmeas:health-check')->everyMinute();
            });
        }

        Event::listen(Login::class, function (Login $e) {
            if ($e->guard !== 'web') return;
            request()->attributes->set('mon_success', true);
            Log::account('login', $e->user->getAuthIdentifier());
        });
        Event::listen(Logout::class, function (Logout $e) {
            if ($e->guard === 'web' && $e->user) Log::account('logout', $e->user->getAuthIdentifier());
        });
        Event::listen(Failed::class, function (Failed $e) {
            if ($e->guard !== 'web') return;
            request()->attributes->set('mon_failed', true);
            // A failed attempt does not establish the identity of the person at the keyboard.
            Log::account('failed', null, $e->user?->getAuthIdentifier());
        });
        Event::listen(RequestHandled::class, function (RequestHandled $e) {
            $r = $e->request;
            $status = $e->response->getStatusCode();
            if ($r->routeIs('login.store') && !$r->attributes->has('mon_failed') && !$r->attributes->has('mon_success')
                && ($status === 422 || $status === 429 ||
                    ($e->response->isRedirect() && $r->hasSession() && $r->session()->has('errors')))) {
                Log::account('failed', null);
            }
            if ($status === 200 && $r->isMethod('GET') && $r->routeIs('routing.analytics.csv')) {
                Log::account('analytics', $r->user()?->getKey());
            }
        });
        Event::listen(Verified::class, fn (Verified $e) => Log::account('verified_email', $e->user->getKey()));
        Event::listen(PasswordReset::class, fn (PasswordReset $e) => Log::account('password', $e->user->getKey()));

        User::created(function (User $user) {
            if (request()->routeIs('register.store')) Log::account('registered', $user->getKey());
            if (request()->routeIs('staff.store')) Log::account('staff_created', request()->user()?->getKey(), $user->getKey());
        });
        User::updated(function (User $user) {
            if (!request()->routeIs('staff.update')) return;
            $actor = request()->user()?->getKey();
            if ($user->wasChanged('active')) Log::account($user->active ? 'enabled' : 'disabled', $actor, $user->getKey());
            if ($user->wasChanged('role_id')) Log::account('role', $actor, $user->getKey());
        });

        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $error) {
            Log::exception($error);
        });
    }
}
