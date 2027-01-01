<?php

namespace App\Services;

use App\Models\Verification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LocalAlerts
{
    private const EARTH_M = 6371008.8;

    // Spherical great-circle distance. A point on the boundary is eligible.
    public static function inside(float $lat, float $lng, float $otherLat, float $otherLng, int $radius): bool
    {
        $a = sin(deg2rad($otherLat - $lat) / 2) ** 2
            + cos(deg2rad($lat)) * cos(deg2rad($otherLat))
            * sin(deg2rad($otherLng - $lng) / 2) ** 2;
        $metres = 2 * self::EARTH_M * asin(sqrt(max(0.0, min(1.0, $a))));
        return $metres <= $radius + 1e-7;
    }

    // Called once within the same transaction as verification. Never replay historic reports.
    public static function deliver(Verification $decision): void
    {
        if (DB::transactionLevel() < 1 || !$decision->wasRecentlyCreated || $decision->decision !== 'Verified') {
            throw new \LogicException('A new verified decision is required.');
        }
        $zone = DB::table('verified_zones')->where('verification_id', $decision->id)->first();
        if (!$zone) {
            throw new \LogicException('A confirmed zone is required.');
        }
        $lat = (float) $zone->centre_latitude;
        $lng = (float) $zone->centre_longitude;
        $radius = (int) $decision->radius_m;
        $time = $decision->getRawOriginal('decided_at');
        // Only a latitude prefilter. Longitude can wrap and district borders are irrelevant.
        $band = rad2deg($radius / self::EARTH_M) + 0.000001;
        DB::table('alert_locations as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.code', 'civilian')->where('u.active', true)->whereNotNull('u.email_verified_at')
            ->where('p.selected_at', '<=', $time)->where('p.expires_at', '>', $time)
            ->whereBetween('p.latitude', [$lat - $band, $lat + $band])
            ->select('p.user_id', 'p.latitude', 'p.longitude')->sharedLock()
            ->chunkById(250, function ($points) use ($decision, $lat, $lng, $radius, $time) {
                $alerts = [];
                foreach ($points as $point) {
                    if (self::inside($lat, $lng, (float) $point->latitude, (float) $point->longitude, $radius)) {
                        $alerts[] = [
                            'user_id' => $point->user_id, 'verification_id' => $decision->id, 'created_at' => $time,
                        ];
                    }
                }
                if ($alerts) {
                    DB::table('local_alerts')->insert($alerts);
                }
            }, 'p.user_id', 'user_id');
        \App\Jobs\DisasterEmail::afterVerification((int)$decision->id);
    }

    // One row per recipient and confirmed verification. A newer status makes it unread again.
    public static function feed(int $user): Builder
    {
        return DB::table('local_alerts as a')
            ->join('verifications as v', 'v.id', '=', 'a.verification_id')
            ->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->join('districts as d', 'd.id', '=', 'i.district_id')
            ->join('disaster_categories as c', 'c.id', '=', 'i.category_id')
            ->join('status_events as s', 's.incident_id', '=', 'i.id')
            ->where('a.user_id', $user)->where('v.decision', 'Verified')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as v2')
                ->whereColumn('v2.incident_id', 'i.id')->whereColumn('v2.revision', '>', 'v.revision'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('status_events as s2')
                ->whereColumn('s2.incident_id', 'i.id')->whereColumn('s2.sequence_no', '>', 's.sequence_no'))
            ->whereIn('s.status', [...ResponseProgress::ROUTABLE, ResponseProgress::CONTROLLED, 'Closed']);
    }

    public static function purge(): int
    {
        return DB::table('alert_locations')->where('expires_at', '<=', now('UTC')->format('Y-m-d H:i:s.u'))->delete();
    }
}
