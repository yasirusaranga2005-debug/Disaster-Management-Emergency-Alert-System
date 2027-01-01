<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ResourceManager
{
    private const PER_PAGE = 12;

    private static function param(Request $request, string $key, int $limit = 40): string
    {
        $value = $request->query($key) ?? '';
        abort_unless(is_string($value) && mb_strlen($value) <= $limit, 400);
        return trim($value);
    }

    public static function screen(Request $request, ?object $record, iterable $history): array
    {
        $panel = self::param($request, 'panel') ?: ($record ? 'edit' : 'directory');
        abort_unless(in_array($panel, $record ? ['edit', 'deactivate'] : ['directory', 'new', 'import'], true), 404);
        $base = compact('panel', 'record', 'history');
        if ($panel === 'deactivate') {
            abort_if(DirectoryPlaces::sample($record), 404);
            abort_unless($record->active, 409, 'This resource is already inactive.');
            return $base;
        }

        $districts = DB::table('districts')->orderBy('name')->get(['id', 'name', 'active']);
        $types = ResourceDirectory::TYPES;
        $base += compact('districts', 'types');
        if ($panel === 'edit' || $panel === 'new') {
            return $base + ['key' => $record?->resource_key ?? 'R-'.strtoupper((string) Str::ulid())];
        }

        $query = ResourceDirectory::latest()->orderBy('r.name')->orderBy('r.resource_key');
        if ($panel === 'import') {
            // Check all current records, including inactive ones, before proposing imports.
            $rows = $query->get(['r.resource_key','r.kind','r.name','r.description','r.latitude','r.longitude','d.name as district']);
            return $base + ['rows' => $rows, 'local' => DirectoryPlaces::examples()];
        }

        $typeOptions = [...$types, 'Police', 'Fire & rescue'];
        $q = self::param($request, 'q', 120);
        $district = self::param($request, 'district');
        $type = self::param($request, 'type');
        $status = self::param($request, 'status');
        $number = self::param($request, 'page');
        abort_unless($district === '' || $districts->contains(fn ($d) => (string) $d->id === $district), 400);
        abort_unless($type === '' || in_array($type, $typeOptions, true), 400);
        abort_unless(in_array($status, ['', 'active', 'inactive'], true), 400);
        abort_unless($number === '' || preg_match('/^[1-9][0-9]{0,7}$/D', $number), 400);

        if ($district !== '') $query->where('r.district_id', (int) $district);
        if ($status !== '') $query->where('r.active', $status === 'active');
        if ($type !== '') $query->where('r.kind', in_array($type, $types, true) ? $type : 'Response unit');

        $rows = $query->get(['r.resource_key','r.kind','r.name','r.description','r.active',
            'r.revision','r.approved','r.route_name','d.name as district','d.active as enabled'])
            ->reject(fn ($item) => DirectoryPlaces::sample($item))
            ->filter(static function ($item) use ($type, $q) {
                $item->service = ResourceDirectory::serviceLabel($item) ?? $item->kind;
                if ($type !== '' && $type !== $item->kind && $type !== $item->service) return false;
                $haystack = implode(' ', [$item->name, $item->district, $item->kind, $item->service]);
                return $q === '' || mb_stripos($haystack, $q) !== false;
            });
        $total = $rows->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, (int) $number));
        $rows = $rows->forPage($page, self::PER_PAGE);
        $filters = array_filter(compact('q', 'district', 'type', 'status'), fn ($value) => $value !== '');
        return $base + compact('rows','total','pages','page','filters','typeOptions','q','district','type','status');
    }

    public static function deactivate(int $actor, string $key, int $revision): void
    {
        $row = ResourceDirectory::latest()->where('r.resource_key', $key)->first(['r.*']);
        abort_unless($row && !DirectoryPlaces::sample($row), 404);
        abort_unless($row->active && (int) $row->revision === $revision, 409, 'Reopen the latest resource version.');
        // Only copy trusted fields from the saved version. save() rechecks the revision in its transaction.
        ResourceDirectory::save($actor, ['active' => false, 'approve' => false] + (array) $row);
    }
}
