<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthorityController extends Controller
{
    private function admin(Request $request, bool $lock = false): void
    {
        $query = User::whereKey($request->user()->getKey())
            ->where('active', true)->whereNotNull('email_verified_at')
            ->whereHas('role', fn ($q) => $q->where('code', 'admin'));

        if ($lock) {
            $query->sharedLock();
        }
        abort_unless($query->first(['id']), 403);
    }

    private function officers()
    {
        return User::where('active', true)->whereNotNull('email_verified_at')
            ->whereHas('role', fn ($q) => $q->where('code', 'officer'));
    }

    public function index(Request $request)
    {
        $this->admin($request);
        $request->validate(['edit' => ['sometimes', 'integer', 'min:1']]);

        $items = DB::table('authorities as a')->join('districts as d', 'a.district_id', '=', 'd.id')
            ->orderBy('d.name')->orderBy('a.name')->get(['a.*', 'd.name as district', 'd.active as district_active']);
        $edit = $request->has('edit') ? $items->firstWhere('id', $request->integer('edit')) : null;
        abort_if($request->has('edit') && !$edit, 404);

        $districts = DB::table('districts')->where('active', true)->orderBy('name')->get(['id', 'name']);
        $categories = DB::table('disaster_categories')->where('active', true)->orderBy('name')->pluck('name', 'id');
        $officers = $this->officers()->orderBy('name')->pluck('name', 'id');
        $rules = DB::table('routing_rules')->where('active', true)->whereIn('category_id', $categories->keys())
            ->get(['category_id', 'authority_id'])->groupBy('authority_id');
        $links = DB::table('officer_authorities')->where('active', true)->whereIn('user_id', $officers->keys())
            ->get(['user_id', 'authority_id'])->groupBy('authority_id');

        foreach ($items as $item) {
            $item->categories = $rules->get($item->id, collect())->pluck('category_id')->all();
            $item->officers = $links->get($item->id, collect())->pluck('user_id')->all();
        }
        /** @var \Illuminate\View\View $view */
        $view = view('routing.authorities', compact('items','edit','districts','categories','officers'));
        return response($request->header('X-DMEAS-Panel') === 'list' ? $view->fragment('list') : $view->render())
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request)
    {
        $this->admin($request);
        $editing = $request->filled('authority_id');

        $rules = [
            'phone' => ['nullable', 'string', 'max:25', 'regex:/\A\+?[0-9][0-9 ()-]{4,23}\z/'],
            'active' => ['required', 'boolean'],
            'categories' => ['required_if:active,1', 'array', 'max:100'],
            'categories.*' => ['integer', 'distinct', 'min:1'],
            'officers' => ['required_if:active,1', 'array', 'max:250'],
            'officers.*' => ['integer', 'distinct', 'min:1'],
        ];

        $data = $request->validate($rules + ($editing ? [
            'authority_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
        ] : [
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'string', 'max:50'],
            'district_id' => ['required', 'integer', 'min:1'],
        ]), [
            'categories.required_if' => 'Select at least one disaster type for an active authority.',
            'officers.required_if' => 'Select at least one active, verified officer for an active authority.',
        ]);

        try {
            DB::transaction(function () use ($request, $editing, $data) {
                $this->admin($request, true);
                $row = $editing ? DB::table('authorities')->where('id', $data['authority_id'])
                    ->lockForUpdate()->first() : null;
                abort_if($editing && !$row, 404);
                if ($row && (int) $row->version !== (int) $data['version']) {
                    throw ValidationException::withMessages(['version' => 'Another administrator updated this authority. Reopen it before saving.']);
                }

                $district = $row ? $row->district_id : $data['district_id'];
                $categories = array_map('intval', $data['categories'] ?? []);
                $officers = array_map('intval', $data['officers'] ?? []);
                $enabled = (bool) $data['active'];

                if ($enabled && (!$categories || !$officers)) {
                    throw ValidationException::withMessages(['active' => 'An active authority needs a disaster type and a verified officer.']);
                }
                if ((!$editing || $enabled) && !DB::table('districts')->where('id', $district)
                    ->where('active', true)->sharedLock()->first(['id'])) {
                    throw ValidationException::withMessages(['district_id' => 'Select an active district.']);
                }
                if (DB::table('disaster_categories')->whereIn('id', $categories)->where('active', true)
                    ->sharedLock()->get(['id'])->count() !== count($categories)) {
                    throw ValidationException::withMessages(['categories' => 'Check the selected disaster types.']);
                }
                if ($this->officers()->whereIn('id', $officers)->sharedLock()->get(['id'])->count() !== count($officers)) {
                    throw ValidationException::withMessages(['officers' => 'Check the selected officer accounts.']);
                }

                $attributes = ['active' => $enabled, 'phone' => $data['phone'] ?? null];
                if ($row) {
                    $id = $row->id;
                    DB::table('authorities')->where('id', $id)->update($attributes + ['version' => $row->version + 1]);
                } else {
                    $id = DB::table('authorities')->insertGetId($attributes + [
                        'district_id' => $district, 'name' => trim($data['name']), 'type' => trim($data['type']),
                    ]);
                }

                $this->syncLinks('routing_rules', 'category_id', $id, $categories);
                $this->syncLinks('officer_authorities', 'user_id', $id, $officers);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['name' => 'An authority with this name already exists in this district.']);
        }

        return to_route('routing.authorities')->with('notice', 'Authority and routing rules saved.');
    }

    // Keep the same link when a category or officer is removed and later re-enabled.
    private function syncLinks(string $table, string $column, int $authority, array $selected): void
    {
        $query = DB::table($table)->where('authority_id', $authority);
        $known = (clone $query)->pluck($column)->all();
        (clone $query)->whereNotIn($column, $selected)->update(['active' => false]);
        (clone $query)->whereIn($column, $selected)->update(['active' => true]);
        foreach (array_diff($selected, $known) as $value) {
            DB::table($table)->insert(['authority_id' => $authority, $column => $value, 'active' => true]);
        }
    }
}
