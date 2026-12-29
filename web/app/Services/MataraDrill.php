<?php

namespace App\Services;

// Fictional training links. They do not describe real streets or a travel itinerary.
final class MataraDrill
{
    public const STARTS = [
        'north' => [5.969, 80.539],
        'east'  => [5.968, 80.556],
        'town'  => [5.955, 80.540],
    ];

    private const NODES = self::STARTS + [
        'ridge' => [5.969, 80.5455], 'upper' => [5.968, 80.551],
        'west' => [5.9648, 80.539], 'cross' => [5.9648, 80.5455],
        'bend' => [5.9648, 80.548], 'park' => [5.963, 80.551],
        'lane' => [5.960, 80.5455], 'lower' => [5.957, 80.5455],
        'fork' => [5.957, 80.540],
        'DEMO-MATARA-MEDICAL' => [5.963, 80.548],
        'DEMO-MATARA-SHELTER' => [5.957, 80.543],
    ];

    // Each sequence is a bidirectional corridor. Repeated junctions allow transfers.
    private const LINKS = [
        ['north','ridge','upper','east'],
        ['north','west','cross','bend','DEMO-MATARA-MEDICAL','park','upper'],
        ['ridge','cross','lane','lower','DEMO-MATARA-SHELTER','fork','town'],
        ['west','fork'], ['upper','bend'], ['park','east'], ['lane','DEMO-MATARA-MEDICAL'],
    ];

    public static function supports(array $item): bool
    {
        $key = $item['key'];
        return in_array($key, ['DEMO-MATARA-MEDICAL','DEMO-MATARA-SHELTER'], true)
            && self::NODES[$key] === [$item['lat'], $item['lng']];
    }

    public static function calculate(string $start, string $end, array $snapshot): ?array
    {
        // Remove blocked links before running Dijkstra. A shorter crossing never wins.
        $adjacent = [];
        foreach (self::LINKS as $link) {
            for ($i = 1; $i < count($link); $i++) {
                $a = $link[$i-1];
                $b = $link[$i];
                $pair = [self::NODES[$a], self::NODES[$b]];
                if (ResourceRoute::blocked($pair, $snapshot)) continue;
                $adjacent[$a][$b] = $adjacent[$b][$a] = ResourceRoute::metres(...$pair);
            }
        }
        $pending = [$start => 0.0];
        $via = $visited = [];
        while ($pending) {
            asort($pending, SORT_NUMERIC);
            $here = array_key_first($pending);
            $cost = $pending[$here];
            if ($here === $end) {
                $path = [self::NODES[$here]];
                while (isset($via[$here])) {
                    $here = $via[$here];
                    $path[] = self::NODES[$here];
                }
                return ['points'=>array_reverse($path), 'metres'=>(int) round($cost)];
            }
            unset($pending[$here]);
            $visited[$here] = true;
            foreach ($adjacent[$here] ?? [] as $next => $weight) {
                if (!isset($visited[$next]) && $cost + $weight < ($pending[$next] ?? INF)) {
                    $pending[$next] = $cost + $weight;
                    $via[$next] = $here;
                }
            }
        }
        return null;
    }
}
