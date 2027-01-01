<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ResourceDirectory
{
    public const TYPES = ['Shelter', 'Hospital', 'Response unit', 'Supplies'];

    // Filter for visibility only AFTER finding the newest version. A retired
    // destination must never expose its previous active version or route.
    public static function latest(): Builder
    {
        return DB::table('resource_versions as r')
            ->join('districts as d','d.id','=','r.district_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('resource_versions as n')
                ->whereColumn('n.resource_key','r.resource_key')
                ->whereColumn('n.revision','>','r.revision'));
    }

    public static function localTime(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i');
    }

    // A stored line includes its real destination. No synthetic connecting
    // segment is drawn from a viewer's chosen point or to a moved facility.
    public static function points(?string $text, float $lat, float $lng): ?array
    {
        if ($text === null || trim($text) === '') return null;
        $lines = preg_split('/\R/u', trim($text));
        if (!$lines || count($lines) < 2 || count($lines) > 60) return null;
        $points = [];
        foreach ($lines as $line) {
            if (!preg_match('/^\s*(-?\d{1,3}(?:\.\d{1,6})?)\s*,\s*(-?\d{1,3}(?:\.\d{1,6})?)\s*$/D', $line, $m)) return null;
            $point = [(float)$m[1], (float)$m[2]];
            if (abs($point[0]) > 85 || abs($point[1]) > 180 || end($points) === $point) return null;
            $points[] = $point;
        }
        if (end($points) !== [$lat, $lng] || $points[0] === [$lat, $lng]) return null;
        return $points;
    }

    public static function serviceLabel(object $row): ?string
    {
        if ($row->kind !== 'Response unit') return null;
        if (preg_match('/\bpolice\b/iu', $row->name)) return 'Police';
        if (preg_match('/\bfire\b/iu', $row->name)) return 'Fire & rescue';
        return null;
    }

    public static function visible(): array
    {
        return self::latest()->where('r.active',true)->where('d.active',true)
            ->orderBy('r.name')->orderBy('r.resource_key')
            ->get(['r.resource_key','r.name','r.kind','r.description','r.latitude','r.longitude',
                'd.name as district','r.reviewed_at','r.approved','r.route_name','r.route_points'])
            ->reject(static fn ($r) => !DirectoryPlaces::examples() && DirectoryPlaces::sample($r))
            ->values()
            ->map(static function ($r) {
                $lat = (float)$r->latitude;
                $lng = (float)$r->longitude;
                $points = $r->approved && $r->route_name ? self::points($r->route_points,$lat,$lng) : null;
                $service = self::serviceLabel($r);
                return [
                    ...($service ? ['service'=>$service] : []),
                    'key'=>$r->resource_key, 'name'=>$r->name, 'kind'=>$r->kind, 'district'=>$r->district,
                    'info'=>$r->description, 'lat'=>$lat, 'lng'=>$lng, 'reviewed'=>self::localTime($r->reviewed_at),
                    'route'=>$points ? ['name'=>$r->route_name, 'points'=>$points] : null,
                ];
            })->all();
    }

    private static function adminLock(int $actor): void
    {
        $user = User::whereKey($actor)->sharedLock()->first();
        abort_unless($user && $user->active && $user->hasVerifiedEmail() && $user->role?->code === 'admin',403);
    }

    public static function save(int $actor, array $data): void
    {
        $line = $data['route_points'] ?? null;
        $label = $data['route_name'] ?? null;
        $approve = (bool)($data['approve'] ?? false);
        if ($line || $label || $approve || $line === '0' || $label === '0') {
            if (!$label || !self::points($line,(float)$data['latitude'],(float)$data['longitude'])) {
                throw ValidationException::withMessages(['route_points'=>
                    'Enter a route name and 2–60 different consecutive points. The last must match the destination exactly.']);
            }
        }
        if ($approve && !$data['active']) {
            throw ValidationException::withMessages(['approve'=>'An inactive destination cannot publish a route.']);
        }

        try {
            DB::transaction(function () use ($data,$actor,$line,$label,$approve) {
                self::adminLock($actor);
                $district = DB::table('districts')->where('id',$data['district_id'])->sharedLock()->first();
                abort_unless($district && ($district->active || !$data['active']),409,'Choose an active district.');
                $key = $data['resource_key'];
                $current = DB::table('resource_versions')->where('resource_key',$key)
                    ->orderByDesc('revision')->value('revision');
                // A user-supplied key can create only a new random-format key.
                if (!$current && !preg_match('/^R-[0-9A-HJKMNP-TV-Z]{26}$/D',$key)) abort(404);
                abort_unless((int)$current === (int)$data['revision'],409,'Record changed. Reopen the latest version.');
                DB::table('resource_versions')->insert([
                    'resource_key'=>$key, 'revision'=>(int)$current+1,
                    'district_id'=>$district->id, 'name'=>$data['name'], 'kind'=>$data['kind'],
                    'description'=>$data['description'], 'latitude'=>$data['latitude'], 'longitude'=>$data['longitude'],
                    'active'=>(bool)$data['active'], 'route_name'=>$label, 'route_points'=>$line, 'approved'=>$approve,
                    'reviewed_by'=>$actor, 'reviewed_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            },3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409,'This revision was saved already. Reopen the directory.');
        }
    }

    public static function demo(int $actor): bool
    {
        abort_unless(DirectoryPlaces::examples(),404);
        try {
            return DB::transaction(function () use ($actor) {
                self::adminLock($actor);
                $id = DB::table('districts')->where('name','Matara')->where('active',true)->sharedLock()->value('id');
                abort_unless($id,409,'An active Matara district is required.');
                $made = false;
                foreach ([
                    ['SHELTER','Shelter','Demo Shelter A','Sample reception desk',5.957000,80.543000],
                    ['MEDICAL','Hospital','Demo Hospital B','Sample medical desk',5.963000,80.548000],
                    ['UNIT','Response unit','Demo Response Unit C','Sample coordination desk',5.971000,80.555000],
                    ['SUPPLY','Supplies','Demo Supplies D','Sample water and supplies desk',5.960000,80.545000],
                ] as [$suffix,$kind,$name,$description,$lat,$lng]) {
                    $key = 'DEMO-MATARA-'.$suffix;
                    if (DB::table('resource_versions')->where('resource_key',$key)->exists()) continue;
                    $shelter = $suffix === 'SHELTER';
                    DB::table('resource_versions')->insert([
                        'resource_key'=>$key,'revision'=>1,'district_id'=>$id,'kind'=>$kind,'name'=>$name,
                        'description'=>$description,'latitude'=>$lat,'longitude'=>$lng,'active'=>true,
                        'route_name'=>$shelter ? 'Training route A' : null,
                        'route_points'=>$shelter ? "5.955000,80.540000\n5.956200,80.540900\n5.957000,80.543000" : null,
                        'approved'=>false,'reviewed_by'=>$actor,'reviewed_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                    ]);
                    $made = true;
                }
                return $made;
            },3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409,'A demo import was already started. Reopen the directory.');
        }
    }
}
