<?php

namespace App\Services;

use RuntimeException;

final class ResourceRoute
{
    public static function revision(array $snapshot): string
    {
        // Only already public data enters the change token.
        return hash('sha256', json_encode([$snapshot, config('resource_routes.local_osrm')],
            JSON_THROW_ON_ERROR));
    }

    public static function inRegion(array $point): bool
    {
        return $point[0] >= 5.8 && $point[0] <= 10.1 && $point[1] >= 79.4 && $point[1] <= 82.1;
    }

    public static function metres(array $a, array $b): float
    {
        $h = sin(deg2rad($b[0] - $a[0])/2)**2
            + cos(deg2rad($a[0]))*cos(deg2rad($b[0]))*sin(deg2rad($b[1] - $a[1])/2)**2;
        return 12742017.6 * asin(sqrt(min(1, max(0, $h))));
    }

    public static function blocked(array $line, array $snapshot): bool
    {
        // A three-decimal centre can move by under 79 m. Enclose the entire
        // confirmed circle, without allowing arbitrary probes of its raw centre.
        $extra = $snapshot['exact'] ? 1 : 80;
        $ys = array_column($line, 0);
        $xs = array_column($line, 1);
        $box = [min($ys),max($ys),min($xs),max($xs)];
        foreach ($snapshot['zones'] as $z) {
            $radius = (int)$z['radius'] + $extra;
            // Conservative bounding box for the supported Sri Lanka region.
            $delta = $radius / 105000;
            if ($box[0] > $z['lat']+$delta || $box[1] < $z['lat']-$delta ||
                $box[2] > $z['lng']+$delta || $box[3] < $z['lng']-$delta) continue;
            if (ResourceAreas::overlaps($line, $z['lat'], $z['lng'], $radius)) return true;
        }
        return false;
    }

    // Return a status and a small, fixed response. No coordinates on any error.
    public static function suggest(array $data): array
    {
        $demo = $data['mode'] === 'drill';
        if ($demo ? !DirectoryPlaces::examples() : config('resource_routes.local_osrm') !== true) {
            return [403, ['reason'=>'disabled']];
        }
        $snapshot = ResourceAreas::snapshot();
        $rev = self::revision($snapshot);
        if ($data['revision'] !== $rev) return [409, ['reason'=>'changed']];
        $item = collect($snapshot['items'])->firstWhere('key', '===', $data['key']);
        if (!$item || !empty($item['referenceOnly']) || !in_array($item['kind'], ['Hospital','Shelter'], true)
            || ($demo && !MataraDrill::supports($item))) return [404, ['reason'=>'unsupported']];
        $start = $demo ? MataraDrill::STARTS[$data['gate']] : [(float)$data['lat'],(float)$data['lng']];
        $end = [$item['lat'], $item['lng']];
        if (!self::inRegion($start) || !self::inRegion($end) || self::metres($start,$end) > 50000) {
            return [422, ['reason'=>'range']];
        }
        if ($item['affected'] || $item['held'] || self::blocked([$end,$end], $snapshot)) {
            return [409, ['reason'=>'destination']];
        }
        if (self::blocked([$start,$start], $snapshot)) return [409, ['reason'=>'start']];
        if ($demo) {
            $result = MataraDrill::calculate($data['gate'], $item['key'], $snapshot);
        } else {
            try {
                $options = LocalRoadRouter::candidates($start, $end);
            } catch (RuntimeException) {
                return [503, ['reason'=>'unavailable']];
            }
            if (!$options) return [409, ['reason'=>'no-road']];
            $result = null;
            // The provider may return alternatives in travel-time order.
            usort($options, fn ($a,$b) => $a['metres'] <=> $b['metres']);
            foreach ($options as $candidate) {
                // Inspect both snap gaps along with every road segment.
                if (!self::blocked([$start, ...$candidate['points'], $end], $snapshot)) {
                    $result = $candidate;
                    break;
                }
            }
        }
        if (!$result) return [409, ['reason'=>'blocked']];
        // Re-read after computation, without a DB lock across a network call.
        if (self::revision(ResourceAreas::snapshot()) !== $rev) return [409, ['reason'=>'changed']];
        return [200, ['revision'=>$rev, 'key'=>$item['key'], 'mode'=>$data['mode']] + $result];
    }
}
