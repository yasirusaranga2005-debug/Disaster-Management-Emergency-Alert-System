<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class DirectoryPlaces
{
    // These fixed public site points are approximate. The administrator reviews them
    // before publication. They are never used as responder positions or dispatch rules.
    public const PLACES = [
        'R-01MATARAP00000000000000001' => [
            'name'=>'Matara Police Station', 'service'=>'Police', 'district'=>'Matara',
            'address'=>'Kumaratunga Mawatha, Matara', 'lat'=>5.94778, 'lng'=>80.54704,
            'source'=>'https://police.lk/telephone-index/', 'label'=>'Sri Lanka Police',
            'pin'=>'https://mapcarta.com/W286996987', 'aliases'=>['Police Matara','Matara Police','Matara Police Headquarters'],
        ],
        'R-01MATARAF00000000000000002' => [
            'name'=>'Matara Fire and Rescue Department', 'service'=>'Fire & rescue', 'district'=>'Matara',
            'address'=>'Municipal Council fire service, Matara', 'lat'=>5.94803, 'lng'=>80.54783,
            'source'=>'https://www.aclgmatara.sp.gov.lk/institution/matara-municipal-council', 'label'=>'Council contact',
            'pin'=>'https://sri-lanka.worldplaces.me/review/148448345-fire-and-rescue-department-matara.html',
            'aliases'=>['Matara Fire Brigade','Fire and Rescue Department Matara','Matara Fire Station'],
        ],
        'R-01MATARAH00000000000000003' => [
            'name'=>'District General Hospital Matara', 'service'=>'Hospital', 'district'=>'Matara',
            'address'=>'Matara town', 'lat'=>5.94791, 'lng'=>80.54966,
            'source'=>'https://leprosycampaign.health.gov.lk/network-curative/', 'label'=>'Ministry of Health',
            'pin'=>'https://mapcarta.com/W362364038', 'aliases'=>['Matara General Hospital','Matara District General Hospital','Matara Hospital'],
        ],
        'R-01GA77EP000000000000000004' => [
            'name'=>'Galle Police Station', 'service'=>'Police', 'district'=>'Galle',
            'address'=>'Wakwella Road, Galle', 'lat'=>6.032958, 'lng'=>80.21723,
            'source'=>'https://police.lk/telephone-index/', 'label'=>'Sri Lanka Police',
            'pin'=>'https://lk.near-place.com/galle-police-station-wakwella-road-galle', 'aliases'=>['Police Galle','Galle Police','Galle Police Headquarters'],
        ],
        'R-01GA77EF000000000000000005' => [
            'name'=>'Galle Fire Brigade', 'service'=>'Fire & rescue', 'district'=>'Galle',
            'address'=>'Galle Municipal Council fire service, Weliwatta', 'lat'=>6.03530, 'lng'=>80.21808,
            'source'=>'https://galle.mc.gov.lk/node/132', 'label'=>'Galle Municipal Council',
            'pin'=>'https://mapcarta.com/W495353942', 'aliases'=>['Galle Fire and Rescue Department','Galle Fire Station','Fire Brigade Galle'],
        ],
        'R-01GA77EH000000000000000006' => [
            'name'=>'National Hospital Galle', 'service'=>'Hospital', 'district'=>'Galle',
            'address'=>'Karapitiya, Galle', 'lat'=>6.06657, 'lng'=>80.22581,
            'source'=>'https://www.cabinetoffice.gov.lk/cab/index.php?Itemid=49&dID=12546&id=16&lang=en&option=com_content&view=article',
            'label'=>'Cabinet Office', 'pin'=>'https://mapcarta.com/W151406006',
            'aliases'=>['Karapitiya Hospital','Karapitiya Teaching Hospital','Teaching Hospital Karapitiya','Galle National Hospital',
                'National Hospital Galle Karapitiya','Karapitiya National Hospital','National Hospital Karapitiya'],
        ],
    ];

    public static function examples(): bool
    {
        return ExampleReview::tools() && config('dmeas_directory.show_examples') === true;
    }

    public static function sample(object $r): bool
    {
        return str_starts_with($r->resource_key, 'DEMO-')
            || preg_match('/^\s*(demo|test|fictional|sample)\b/i',$r->name) === 1
            || ExampleReview::numbered($r->name)
            || preg_match('/^\s*(?:coursework simulation|fictional location|sample resource|demo resource)\b/i',$r->name) === 1
            || preg_match('/\b(coursework simulation|training only|fictional location)\b/i',$r->description) === 1;
    }

    public static function kind(array $p): string
    {
        return $p['service'] === 'Hospital' ? 'Hospital' : 'Response unit';
    }

    private static function normal(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($name)));
    }

    // Match hidden versions too. Re-import must never reactivate a retired location.
    public static function candidates(Collection $rows, Collection $districts): array
    {
        $result = [];
        foreach (self::PLACES as $key=>$p) {
            $district = $districts->firstWhere('name', $p['district']);
            $names = array_map(self::normal(...), [$p['name'], ...$p['aliases']]);
            $entry = $rows->firstWhere('resource_key', $key);
            if (!$entry) {
                $entry = $rows->first(static function ($row) use ($p,$names) {
                    if ($p['district'] !== $row->district) return false;
                    if (in_array(self::normal($row->name), $names, true)) return true;
                    return $row->kind === self::kind($p) && !self::sample($row)
                        && LocalAlerts::inside($p['lat'],$p['lng'],(float)$row->latitude,(float)$row->longitude,65);
                });
            }
            $result[$key] = $p + ['entry'=>$entry, 'district_id'=>($district && $district->active) ? $district->id : null];
        }
        return $result;
    }

    public static function publish(int $actor, array $keys): int
    {
        return DB::transaction(static function () use ($actor, $keys) {
            $districts = DB::table('districts')->whereIn('name', array_unique(array_column(self::PLACES, 'district')))
                ->orderBy('id')->sharedLock()->get(['id','name','active']);
            $rows = ResourceDirectory::latest()->get(['r.*','d.name as district']);
            $options = self::candidates($rows,$districts);
            foreach ($keys as $key) {
                $p = $options[$key] ?? null;
                if (!$p || $p['entry'] || !$p['district_id']) {
                    throw ValidationException::withMessages(['places'=>'Directory changed or a match already exists. Review the list again. No new entries saved.']);
                }
                ResourceDirectory::save($actor, [
                    'resource_key'=>$key, 'revision'=>0, 'kind'=>self::kind($p),
                    'name'=>$p['name'], 'district_id'=>$p['district_id'],
                    'description'=>$p['address'].'. Approximate site location. Confirm access with the facility.',
                    'latitude'=>$p['lat'], 'longitude'=>$p['lng'], 'active'=>true,
                ]);
            }
            return count($keys);
        },3);
    }
}
