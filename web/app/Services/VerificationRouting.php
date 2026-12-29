<?php

namespace App\Services;

use App\Models\Incident;
use App\Models\Verification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class VerificationRouting
{
    public static function suggestion(string $category, string $severity): ?int
    {
        $rules = config('affected_areas', []);
        $metres = $rules[$category][$severity] ?? null;
        return is_int($metres) && $metres >= 1 && $metres <= 100000 ? $metres : null;
    }

    // Each officer routes only their own latest verified decisions.
    public static function cases(int $officerId): Builder
    {
        return DB::table('verifications as v')
            ->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->join('districts as d', 'd.id', '=', 'i.district_id')
            ->join('disaster_categories as c', 'c.id', '=', 'i.category_id')
            ->join('status_events as s', 's.incident_id', '=', 'i.id')
            ->where('v.officer_id', $officerId)->where('i.reporter_id', '<>', $officerId)
            ->where('v.decision', 'Verified')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('verifications as newer')
                ->whereColumn('newer.incident_id', 'v.incident_id')
                ->whereColumn('newer.revision', '>', 'v.revision'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('status_events as later')
                ->whereColumn('later.incident_id', 's.incident_id')
                ->whereColumn('later.sequence_no', '>', 's.sequence_no'));
    }

    public static function matches(int $officerId): Builder
    {
        return self::cases($officerId)
            ->join('routing_rules as rr', 'rr.category_id', '=', 'i.category_id')
            ->join('authorities as a', 'a.id', '=', 'rr.authority_id')
            ->join('officer_authorities as oa', 'oa.authority_id', '=', 'a.id')
            ->whereColumn('a.district_id', 'i.district_id')
            ->where('oa.user_id', $officerId)->whereIn('s.status', ResponseProgress::ROUTABLE)
            ->where('oa.active', true)->where('a.active', true)->where('rr.active', true)
            ->where('d.active', true)->where('c.active', true);
    }

    // Called once, after both inserts, inside the officer's decision transaction.
    // The verification already owns the approved radius, severity, revision, officer and time.
    public static function record(Incident $report, Verification $decision): int
    {
        if (DB::transactionLevel() < 1 || !$decision->wasRecentlyCreated ||
            $decision->decision !== 'Verified' || (int) $decision->incident_id !== (int) $report->id) {
            throw new \LogicException('A new verified decision is required.');
        }

        $category = DB::table('disaster_categories')->where('id', $report->category_id)
            ->sharedLock()->value('name');
        DB::table('verified_zones')->insert([
            'verification_id' => $decision->id,
            'centre_latitude' => $report->latitude,
            'centre_longitude' => $report->longitude,
            'suggested_radius_m' => self::suggestion((string) $category, $decision->confirmed_severity),
        ]);
        
        // In-app delivery depends on the confirmed area, even if no office matches.
        LocalAlerts::deliver($decision);

        $matches = self::matches((int) $decision->officer_id)
            ->where('v.id', $decision->id)->where('s.status', 'Verified')
            ->orderBy('a.id')->sharedLock()->get(['a.id', 'a.version']);

        foreach ($matches as $office) {
            // Keep the verifying officer as the owner for Team assignments.
            $id = DB::table('referrals')->insertGetId([
                'verification_id' => $decision->id,
                'authority_id' => $office->id,
                'routed_by' => $decision->officer_id,
                'routed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            DB::table('automatic_referrals')->insert([
                'referral_id' => $id,
                'authority_version' => $office->version,
            ]);
        }

        // Zero matches is valid. Authority routing keeps this case in Needs review.
        return $matches->count();
    }
}
