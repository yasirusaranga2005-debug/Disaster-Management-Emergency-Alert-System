<?php

namespace App\Providers;

use App\Console\Commands\{PushSetup,PushSend};
use App\Models\User;
use App\Services\BrowserPush;
use Illuminate\Auth\Events\{Login,Logout,PasswordReset};
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\{DB,Event};
use Illuminate\Support\ServiceProvider;

final class BrowserPushServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/browser-push.php'));
        if ($this->app->runningInConsole()) {
            $this->commands([PushSetup::class,PushSend::class]);
            $this->callAfterResolving(Schedule::class,function (Schedule $schedule) {
                $schedule->command('dmeas:push-send')->everyTenSeconds()
                    ->withoutOverlapping(3)->runInBackground();
            });
        }
        // Same browser changing accounts must opt in again. Keep other devices untouched.
        Event::listen([Login::class,Logout::class],function ($event) {
            if ($event->guard!=='web' || !request()->hasSession()) return;
            // Keep the reminder through intended redirects. Only the first full civilian page consumes it.
            request()->session()->forget('dmeas_push_signin');
            $civilianLogin = $event instanceof Login && config('browser_push.enabled')
                && $event->user instanceof User && BrowserPush::eligible($event->user);
            if ($civilianLogin) {
                request()->session()->put('dmeas_push_signin', (string) $event->user->getKey());
            }
            $browser = BrowserPush::browser(request());
            if (!$browser) return;
            try {
                // Re-authentication after session timeout must not cancel or renew an active opt-in.
                if ($civilianLogin && DB::table('push_devices')->where('browser_hash', $browser)
                    ->where('user_id', $event->user->getKey())->where('expires_at', '>', BrowserPush::now())->exists()) {
                    return;
                }
                BrowserPush::revoke(request());
                cookie()->queue(cookie()->forget(BrowserPush::COOKIE,'/'));
            } catch (\Throwable) {
                // Never prevent sign-out because of an ancillary device-store outage.
                logger()->warning('DMEAS browser notification cleanup unavailable.');
            }
        });
        Event::listen(PasswordReset::class,fn($e)=>$this->clear((int)$e->user->getKey()));
        User::updated(function(User $u) {
            if ($u->wasChanged(['active','role_id','email','email_verified_at','password'])) $this->clear((int)$u->getKey());
        });
    }

    private function clear(int $user): void
    {
        if (!config('browser_push.enabled')) return;
        DB::table('push_devices')->where('user_id',$user)->delete();
    }
}
