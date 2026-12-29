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