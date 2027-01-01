<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class LankaSites
{
    // Supplemental map data. Never creates, approves or modifies a managed resource.
    public static function merge(array $items): array
    {
        if (config('dmeas_alertmap.national') !== true) return $items;
        $active = array_fill_keys(DB::table('districts')->where('active',true)->pluck('name')->all(),true);
        $hidden = array_fill_keys(config('dmeas_alertmap.hide',[]),true);
        $existing = [];
        // Include retired sites and previous names/coordinates so a moved or
        // deactivated resource cannot reappear at its old point from the overlay.
        foreach (DB::table('resource_versions as r')->join('districts as d','d.id','=','r.district_id')
            ->get(['r.name','r.resource_key','r.kind','r.description','r.latitude','r.longitude','d.name as district']) as $entry) {
            if (DirectoryPlaces::sample($entry)) continue;
            $existing[$entry->district][]=$entry;
        }
        $sites = self::rows(resource_path('dmeas-lanka.json'));
        $local = storage_path('app/dmeas-shelters.json');
        if (is_file($local)) $sites = array_merge($sites,self::rows($local));
        foreach ($sites as $record) {
            if (!is_array($record) || count($record)!==6 || !array_is_list($record)) continue;
            [$id,$service,$name,$district,$lat,$lng] = $record;
            if (!is_string($id) || !preg_match('/^[NWRS][1-9][0-9]{0,14}$/D',$id) ||
                !is_string($district) || !isset($active[$district]) || !is_string($name) ||
                !is_numeric($lat) || !is_numeric($lng) || !ResourceRoute::inRegion([(float)$lat,(float)$lng])) continue;
            $shelter=$id[0]==='S';
            if ($shelter ? $service!=='Shelter' : !in_array($service,['Hospital','Police','Specialist care','Medical centre','Fire & rescue','Ambulance station'],true)) continue;
            $key=($shelter?'NSDI-':'OSM-').$id;
            if (isset($hidden[$key])) continue;
            $kind=match($service) {
                'Hospital','Shelter','Specialist care','Medical centre'=>$service,
                default=>'Response unit',
            };
            foreach ($existing[$district] ?? [] as $prior) {
                $type=ResourceDirectory::serviceLabel($prior) ?? $prior->kind;
                if ($type!==$service && $type!==$kind && !($service==='Specialist care' && $type==='Hospital')) continue;
                if (LocalAlerts::inside($lat,$lng,$prior->latitude,$prior->longitude,85) ||
                    (strcasecmp($name,$prior->name)===0 && LocalAlerts::inside($lat,$lng,$prior->latitude,$prior->longitude,1500))) continue 2;
            }
            $items[] = [
                'key'=>$key,'kind'=>$kind,'service'=>$service,'name'=>$name,'district'=>$district,
                'info'=>$shelter ? 'NSDI reference only. Opening and evacuation use are unconfirmed. Check with local authorities.'
                    : 'OpenStreetMap listing. Check current services and access before travel.',
                'lat'=>(float)$lat,'lng'=>(float)$lng,'reviewed'=>null,'route'=>null,
                'source'=>$shelter?'NSDI':'OSM','referenceOnly'=>$shelter,
            ];
        }
        return $items;
    }

    private static function rows(string $file): array
    {
        if (!is_readable($file)) return [];
        $data = json_decode((string)file_get_contents($file),true,6);
        return is_array($data) && array_is_list($data) ? $data : [];
    }
}
