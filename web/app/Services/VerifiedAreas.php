<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class VerifiedAreas
{
    // Raw centres stay inside the application. Use forDisplay() for all browser output.
    public static function current(): Collection
    {
        return self::openQuery()
            ->orderByDesc('s.recorded_at')->orderByDesc('s.id')
            ->get(['i.reference', 'd.name as district', ReportLabel::category(), 'v.confirmed_severity',
                'v.radius_m', 's.status', 's.recorded_at', 'z.centre_latitude', 'z.centre_longitude']);
    }

    public static function openCount(): int
    {
        return self::openQuery()->count();
    }

    // Same verification and closure rules as the map. No coordinates or account data.
    public static function dashboardOverview(): array
    {
        $districts = self::openQuery()
            ->groupBy('d.name', 'v.confirmed_severity')
            ->orderBy('d.name')->orderBy('v.confirmed_severity')
            ->get(['d.name as district', 'v.confirmed_severity as severity', DB::raw('COUNT(*) as total')])
            ->map(static fn ($row) => [
                'district' => $row->district, 'severity' => $row->severity, 'total' => (int)$row->total,
            ])->all();

        $recent = self::openQuery()->orderByDesc('s.recorded_at')->orderByDesc('s.id')->limit(4)
            ->get(['i.reference','d.name as district',ReportLabel::category(),'v.confirmed_severity','s.status','s.recorded_at'])
            ->map(static fn ($row) => [
                'district'=>$row->district,'category'=>$row->category,'severity'=>$row->confirmed_severity,
                'reference'=>$row->reference,'status'=>$row->status,
                'updated'=>CarbonImmutable::parse($row->recorded_at,'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i'),
            ])->all();

        return ['districts'=>$districts, 'recent'=>$recent];
    }

    private static function openQuery(): \Illuminate\Database\Query\Builder
    {
        // One currently verified zone per open incident. Never fall back to
        // incidents.latitude, user locations, older decisions or suggested radii.
        return DB::table('verified_zones as z')
            ->join('verifications as v', 'v.id', '=', 'z.verification_id')
            ->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->join('districts as d', 'd.id', '=', 'i.district_id')
            ->join('disaster_categories as c', 'c.id', '=', 'i.category_id')
            ->join('status_events as s', 's.incident_id', '=', 'i.id')
            ->where('v.decision', 'Verified')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as newer')
                ->whereColumn('newer.incident_id', 'i.id')->whereColumn('newer.revision', '>', 'v.revision'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('status_events as later')
                ->whereColumn('later.incident_id', 'i.id')->whereColumn('later.sequence_no', '>', 's.sequence_no'))
            ->whereIn('s.status', [...ResponseProgress::ROUTABLE, ResponseProgress::CONTROLLED])
            ->whereBetween('v.radius_m', [1, 100000]);
    }

    public static function forDisplay(Collection $rows): array
    {
        $exact = app()->environment('local', 'testing') && config('incident_map.exact_demo') === true;

        return [
            'exact' => $exact,
            'zones' => $rows->map(static fn ($row) => [
                'reference' => $row->reference,
                'district' => $row->district,
                'category' => $row->category,
                'severity' => $row->confirmed_severity,
                'radius' => (int) $row->radius_m,
                'status' => $row->status,
                'updated' => CarbonImmutable::parse($row->recorded_at, 'UTC')
                    ->setTimezone('Asia/Colombo')->format('d M Y, H:i'),
                'lat' => round((float) $row->centre_latitude, $exact ? 6 : 3),
                'lng' => round((float) $row->centre_longitude, $exact ? 6 : 3),
            ])->all(),
        ];
    }
}
