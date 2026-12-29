<?php

use App\Models\User;
use App\Services\PrivateLive;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel(PrivateLive::PATTERN, static function (?User $user, string $role, string $key): bool {
    return PrivateLive::allows(request(), $user, $role, $key);
}, ['guards'=>['web']]);
