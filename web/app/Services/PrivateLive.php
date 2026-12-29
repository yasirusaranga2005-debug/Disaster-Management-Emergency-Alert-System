<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class PrivateLive
{
    public const PATTERN = 'dmeas.live.{role}.{key}';
    public const ROLES = [
        'civilian'=>'Civilian', 'officer'=>'Government Officer',
        'responder'=>'Emergency Responder', 'admin'=>'Administrator',
    ];

    /** Return the internal, unprefixed name only for an eligible account. */
    public static function identity(int $id, ?Request $request=null): ?array
    {
        if ($id < 1) return null;
        $user = User::query()->with('role')->whereKey($id)->where('active',true)
            ->whereNotNull('email_verified_at')->first();
        $role = $user?->role?->code;
        $secret = config('app.key');
        if (!isset(self::ROLES[$role]) || !is_string($secret) || $secret==='') return null;
        if ($request !== null) {
            if (!$request->hasSession() || (string) $request->user('web')?->getAuthIdentifier() !== (string)$id) return null;
            $stored = $request->session()->get('password_hash_web');
            if (!is_string($stored) || !hash_equals(Auth::guard('web')->hashPasswordForCookie($user->getAuthPassword()),$stored)) {
                return null;
            }
        }
        return ['role'=>$role, 'channel'=>self::nameFor($id, $role)];
    }

    // Pure name generation. Subscriptions still require allows() and a fresh web session.
    public static function nameFor(int $id, string $role): string
    {
        $secret = config('app.key');
        if ($id < 1 || !isset(self::ROLES[$role]) || !is_string($secret) || $secret === '') {
            throw new \InvalidArgumentException('Invalid live account.');
        }
        $key = hash_hmac('sha256', "dmeas.live.v1|$role|$id", $secret);
        return "dmeas.live.$role.$key";
    }

    public static function allows(Request $request, ?User $user, string $role, string $key): bool
    {
        if (!$user || !$request->isMethod('POST') || !$request->hasSession() || !isset(self::ROLES[$role])
            || !preg_match('/\A[a-f0-9]{64}\z/',$key)) return false;
        $channel = "dmeas.live.$role.$key";
        $socket = $request->input('socket_id');
        $csrf = $request->header('X-CSRF-TOKEN');
        $token = $request->session()->token();
        if (!is_string($socket) || !preg_match('/\A[0-9]{1,24}\.[0-9]{1,24}\z/',$socket)
            || $request->input('channel_name') !== 'private-'.$channel
            || !is_string($token) || $token==='' || !is_string($csrf) || !hash_equals($token,$csrf)) return false;
        $own = self::identity((int)$user->getAuthIdentifier(),$request);
        return $own !== null && hash_equals($own['channel'],$channel);
    }
}
