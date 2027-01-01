<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
Artisan::command('dmeas:first-admin', function () {

    $role = \App\Models\Role::where('code', 'admin')
        ->firstOrFail();

    if ($role->users()->exists()) {
        return $this->error(
            'An administrator already exists.'
        );
    }

    $email = mb_strtolower(
        trim((string) $this->ask('Admin email'))
    );

    $password = (string) $this->secret('New password');

    $confirm = (string) $this->secret('Confirm password');

    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        mb_strlen($password) < 15 ||
        strlen($password) > 72 ||
        str_contains($password, "\0") ||
        $password !== $confirm
    ) {
        return $this->error(
            'Check the email and both passwords.'
        );
    }

    \Illuminate\Support\Facades\Cache::lock(
        'first-admin', 20
    )->block(5, function () use ($role, $email, $password) {

        if (
            $role->users()->exists() ||
            \App\Models\User::where('email', $email)->exists()
        ) {
            return $this->error(
                'Admin or email already exists.'
            );
        }

        $role->users()->create([
            'name' => 'DMEAS Administrator',
            'email' => $email,
            'password' => $password,
        ]);

        $this->info('Administrator created.');
    });
});

// Automatically remove expired civilian locations
\Illuminate\Support\Facades\Schedule::call(fn () => \App\Services\LocalAlerts::purge())
    ->name('dmeas:expire-alert-locations')->everyMinute();

\Illuminate\Support\Facades\Schedule::call(fn () => \App\Services\ResponseTracking::purge())
    ->name('dmeas:expire-team-points')->everyMinute();
if (app()->environment('local')) {
    \Illuminate\Foundation\DevCommands::artisan(
        'schedule:work',
        'scheduler'
    );
}

if (\App\Jobs\DisasterEmail::enabled()) {
    \Illuminate\Foundation\DevCommands::artisan(
        'queue:work database --queue=dmeas-mail --sleep=1 --tries=1 --timeout=45', 'alert-mail'
    );
}

\Illuminate\Support\Facades\Artisan::command('dmeas:alert-check', function () {
    $this->line('Read-only configuration check. No SMTP login, messages or database changes.');
    $this->line('Dedicated mail worker: '.(\App\Jobs\DisasterEmail::enabled()?'enabled (dmeas-mail)':'off'));
    $this->line('Verified recipient filter: '.(trim((string)config('dmeas_alertmap.only'))!==''?'one address':'all matching civilians'));
    $this->line('SMTP selected: '.(config('mail.mailers.'.config('mail.default').'.transport')==='smtp'?'yes':'no'));
    $this->line('Email setting: '.(config('dmeas_alertmap.email')?'on':'off'));
    $this->line('Sri Lanka layer: '.(config('dmeas_alertmap.national')?'on':'off'));
    $this->line('NSDI reference file: '.(is_file(storage_path('app/dmeas-shelters.json'))?'present':'not loaded'));
});


// BEGIN DMEAS local OSRM v1
if (app()->runningInConsole() && app()->environment('local')) {
    (static function (): void {
        $raw = config('resource_routes.osrm_port');
        $port = (is_int($raw) || is_string($raw)) && preg_match('/^[1-9][0-9]{3,4}$/D', (string) $raw)
            && (int) $raw >= 1024 && (int) $raw <= 65535 ? (int) $raw : null;
        $enabled = config('resource_routes.local_osrm') === true;
        if ($enabled && $port !== null) {
            \Illuminate\Foundation\DevCommands::register('node dmeas-osrm.cjs --watch '.$port, 'osrm');
        }
        \Illuminate\Support\Facades\Artisan::command('dmeas:osrm-check', function () use ($enabled, $port) {
            if (!$enabled || $port === null) {
                $this->error('Check DMEAS_LOCAL_OSRM=true and DMEAS_OSRM_PORT=15000. Clear config and restart dev.');
                return 1;
            }
            $this->line('Checking local routing on 127.0.0.1:'.$port.' using fixed test points.');
            try {
                $routes = \App\Services\LocalRoadRouter::candidates([5.971479, 80.539459], [5.963724, 80.548647]);
                if ($routes) {
                    $this->info('PASS | Laravel -> local OSRM | Sri Lanka road route OK');
                    return 0;
                }
                $this->warn('OSRM responded without a usable route. Check the Sri Lanka driving data.');
            } catch (\Throwable) {
                $this->error('Local routing unavailable. Check the osrm process, Docker Desktop and the port.');
            }
            return 1;
        })->purpose('Check the local Sri Lanka routing service using a fixed pair of points');
    })();
}
// END DMEAS local OSRM v1
