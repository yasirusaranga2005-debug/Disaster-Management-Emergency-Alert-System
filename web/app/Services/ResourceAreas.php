<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class ResourceAreas
{
    public static function snapshot(): array
    {
        // Read the current directory and zones in the same transaction. Never read
        // the Civilian's alert location or the private incident text.
        [$zones, $items] = DB::transaction(static fn () => [
            VerifiedAreas::current(), LankaSites::merge(ResourceDirectory::visible()),
        ]);
        foreach ($items as &$item) {
            $item['affected'] = [];
            $item['held'] = false;
            foreach ($zones as $zone) {
                $lat = (float) $zone->centre_latitude;
                $lng = (float) $zone->centre_longitude;
                $radius = (int) $zone->radius_m;
                if (LocalAlerts::inside($lat, $lng, $item['lat'], $item['lng'], $radius)) {
                    $item['affected'][] = $zone->reference;
                }
                if ($item['route'] && ($item['affected'] ||
                    self::overlaps($item['route']['points'], $lat, $lng, $radius))) {
                    // A display hold is temporary. Keep the administrator's original version.
                    $item['route'] = null;
                    $item['held'] = true;
                }
            }
        }
        unset($item);
        return ['items' => $items] + VerifiedAreas::forDisplay($zones);
    }

    // Check each segment of the stored training polyline. Its endpoints
    // can both be outside even when the middle crosses a confirmed circle.
    public static function overlaps(array $points, float $lat, float $lng, int $radius): bool
    {
        $budget = 512;
        $band = $radius / 111000.0 + 0.00001;
        for ($n = 1; $n < count($points); ++$n) {
            [$y0, $x0] = $points[$n - 1];
            [$y1, $x1] = $points[$n];
            if (min($y0, $y1) > $lat + $band || max($y0, $y1) < $lat - $band) continue;
            if (abs($x0 - $x1) > 180) return true;
            if (self::segment($y0, $x0, $y1, $x1, $lat, $lng, $radius, $budget)) return true;
        }
        return false;
    }

    private static function segment(float $y0, float $x0, float $y1, float $x1,
        float $lat, float $lng, int $radius, int &$budget): bool
    {
        // Match Leaflet's Web Mercator segments. Distance from their midpoint to
        // any point is bounded by the sum of latitude and longitude travel.
        $mercator = (asinh(tan(deg2rad($y0))) + asinh(tan(deg2rad($y1)))) / 2;
        $y = rad2deg(atan(sinh($mercator)));
        $x = ($x0 + $x1) / 2;
        $bound = 111196 * (max(abs($y0 - $y), abs($y1 - $y)) + abs($x1 - $x0) / 2);
        if (!LocalAlerts::inside($lat, $lng, $y, $x, $radius + (int) ceil($bound))) return false;
        // Hold conservatively on tangency, sub-metre uncertainty or exhausted budget.
        if ($bound <= 0.5 || --$budget <= 0 || LocalAlerts::inside($lat, $lng, $y, $x, $radius)) return true;
        return self::segment($y0, $x0, $y, $x, $lat, $lng, $radius, $budget)
            || self::segment($y, $x, $y1, $x1, $lat, $lng, $radius, $budget);
    }
}
