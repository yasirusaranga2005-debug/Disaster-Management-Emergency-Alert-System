<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class LocalRoadRouter
{
    private static function routeUrl(): string
    {
        // Laravel's cached config may contain a decimal string or an integer.
        // Never take a host, URL or port from a browser request.
        $port = config('resource_routes.osrm_port', 5000);
        if ((!is_int($port) && !is_string($port))
            || !preg_match('/^[1-9][0-9]{3,4}$/D', (string)$port)
            || (int)$port < 1024 || (int)$port > 65535) {
            throw new RuntimeException('Invalid local OSRM port.');
        }
        return 'http://127.0.0.1:'.(int)$port.'/route/v1/driving/';
    }
    private const LIMIT = 524288;

    // Keep the host, car profile and options under server control. Never retry elsewhere.
    public static function candidates(array $start, array $end): array
    {
        $pair = sprintf('%.6F,%.6F;%.6F,%.6F', $start[1], $start[0], $end[1], $end[0]);
        try {
            $response = Http::acceptJson()->connectTimeout(1)->timeout(4)->withoutRedirecting()
                ->withOptions([
                    'proxy'=>'', 'decode_content'=>false,
                    'progress'=>static function ($length, $received) {
                        if (max($length, $received) > self::LIMIT) throw new RuntimeException();
                    },
                ])->get(self::routeUrl().$pair.'?geometries=geojson&overview=full&steps=false'
                    .'&alternatives=true&radiuses=75;75&generate_hints=false');
            if (!in_array($response->status(), [200,400], true)
                || strlen($response->body()) > self::LIMIT) throw new RuntimeException();
            $data = json_decode($response->body(), true, 24, JSON_THROW_ON_ERROR);
            if (in_array($data['code'] ?? '', ['NoRoute','NoSegment'], true)) return [];
            if (!$response->ok() || ($data['code'] ?? '') !== 'Ok'
                || !is_array($data['routes'] ?? null) || !array_is_list($data['routes'])) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            // HTTP exceptions can contain the full coordinates. Discard them here.
            throw new RuntimeException('Local road service unavailable.');
        }

        $options = [];
        foreach (array_slice($data['routes'], 0, 3) as $route) {
            if (!is_array($route)) continue;
            $line = self::parse($route, $start, $end);
            if ($line) $options[] = $line;
        }
        return $options;
    }

    private static function number(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && is_finite($value);
    }

    private static function parse(array $route, array $from, array $to): ?array
    {
        $length = $route['distance'] ?? null;
        $coords = $route['geometry']['coordinates'] ?? null;
        if (!self::number($length) || $length < 1 || $length > 100000
            || ($route['geometry']['type'] ?? '') !== 'LineString'
            || !is_array($coords) || !array_is_list($coords) || count($coords) < 2 || count($coords) > 4096) {
            return null;
        }
        $points = [];
        $measured = 0;
        foreach ($coords as $pair) {
            if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2
                || !self::number($pair[0]) || !self::number($pair[1])) return null;
            $next = [$pair[1], $pair[0]]; // OSRM longitude first, Leaflet latitude first.
            if (!ResourceRoute::inRegion($next)) return null;
            if ($points) $measured += ResourceRoute::metres(end($points), $next);
            $points[] = $next;
        }
        $first = ResourceRoute::metres($from, $points[0]);
        $last = ResourceRoute::metres($to, end($points));
        if ($first > 75 || $last > 75 || $measured < 1 || abs($measured - $length) > max(10, 0.10*$length)) {
            return null;
        }
        // Gaps are disclosed separately. No straight-line connectors are drawn.
        return ['points'=>$points, 'metres'=>(int) round($length),
            'gaps'=>[(int) ceil($first), (int) ceil($last)]];
    }
}
