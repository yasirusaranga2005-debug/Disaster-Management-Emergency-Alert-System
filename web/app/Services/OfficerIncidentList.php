<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class OfficerIncidentList
{
    // The caller supplies an officer-scoped query with the latest status as s.
    // One page contains incidents, even when each has many referrals or teams.
    public static function read(Request $request, Builder $source): array
    {
        $inputs = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'scope' => ['nullable', 'in:all,open,closed'],
            'q' => ['nullable', 'string', 'max:150'],
        ]);
        $q = trim($inputs['q'] ?? '');
        $scope = $inputs['scope'] ?? 'all';
        $query = clone $source;
        if ($q !== '') {
            $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $match) use ($like) {
                foreach (['i.title', 'i.reference', 'd.name', 'c.name'] as $field) {
                    $match->orWhereRaw("$field LIKE ? ESCAPE '!'", [$like]);
                }
            });
        }

        $query->selectRaw("i.id AS incident_id, COALESCE(s.status, 'Unavailable') AS stage,
            MAX(v.decided_at) AS verified_at")->groupBy('i.id', 's.status');
        $list = DB::query()->fromSub($query, 'incidents_by_officer');
        $stats = (clone $list)->selectRaw("COUNT(*) AS total_count,
            COUNT(CASE WHEN stage = 'Closed' THEN 1 END) AS closed_count")->first();
        $total = (int) $stats->total_count;
        $closed = (int) $stats->closed_count;
        $counts = ['all' => $total, 'open' => $total - $closed, 'closed' => $closed];
        if ($scope !== 'all') {
            $list->where('stage', $scope === 'closed' ? '=' : '<>', 'Closed');
        }

        $size = 8;
        $page = min((int) ($inputs['page'] ?? 1), max(1, (int) ceil($counts[$scope] / $size)));
        $items = $list->orderByRaw("CASE WHEN stage = 'Closed' THEN 1 ELSE 0 END")
            ->orderByDesc('verified_at')->orderByDesc('incident_id')
            ->forPage($page, $size)->get();
        $pager = new LengthAwarePaginator($items, $counts[$scope], $size, $page, [
            'path' => $request->url(),
            'query' => ['scope' => $scope, 'q' => $q],
        ]);
        return compact('q', 'scope', 'counts', 'pager');
    }
}