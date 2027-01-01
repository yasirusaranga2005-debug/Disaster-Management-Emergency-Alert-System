<?php

namespace App\Http\Controllers;

use App\Services\ResourceDirectory;
use App\Services\DirectoryPlaces;
use App\Services\ResourceAreas;
use App\Services\ResourceRoute;
use App\Services\MataraDrill;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\ResourceManager;
use Illuminate\Validation\Rule;

class EmergencyResourceController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store'];

    private function access(Request $request, bool $admin = false): string
    {
        $user = $request->user();
        $role = $user->role?->code;
        abort_unless($user->active && $user->hasVerifiedEmail()
            && in_array($role, $admin ? ['admin'] : ['admin','civilian','officer','responder'], true),403);
        return $role;
    }

    public function index(Request $request)
    {
        $role = $this->access($request);
        $snapshot = ResourceAreas::snapshot();
        return response()->view('finder.index', [
            'routeRevision'=>ResourceRoute::revision($snapshot),
            'roadEnabled'=>config('resource_routes.local_osrm') === true,
            'admin'=>$role === 'admin', 'local'=>DirectoryPlaces::examples(),
            'types'=>ResourceDirectory::TYPES,
        ] + $snapshot,200,self::HEADERS);
    }

    public function updates(Request $request)
    {
        $role = $this->access($request);
        $result = ResourceAreas::snapshot();
        if ($request->query('areas') !== '1') {
            // Keep the earlier feed contract. A withheld route stays withheld for old clients too.
            $result = ['items' => array_map(static function (array $row) {
                unset($row['affected'], $row['held']);
                return $row;
            }, $result['items'])];
        } else {
            $result['routeRevision'] = ResourceRoute::revision($result);
            // Suppress a repeated nationwide response body on unchanged five-second checks.
            $token = ($role === 'admin' ? 'yes' : 'no').'-'.$result['routeRevision'];
            if ($request->header('X-DMEAS-Snapshot') === $token) {
                return response()->noContent(204, self::HEADERS);
            }
        }
        return response()->json($result + ['admin'=>$role === 'admin'],200,self::HEADERS);
    }

    public function suggest(Request $request)
    {
        $role = $this->access($request);
        $bad = static fn () => response()->json(['reason'=>'invalid'], 422, self::HEADERS);
        if (!$request->isJson() || $request->query() || strlen($request->getContent()) > 1024) return $bad();
        $input = $request->json()->all();
        $drill = ($input['mode'] ?? '') === 'drill';
        $coord = ['required','numeric','regex:/^\d{1,3}(?:\.\d{1,6})?$/D'];
        $rules = [
            'key'=>['required','string','regex:/^[A-Z0-9-]{1,40}$/D'],
            'revision'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'mode'=>['required','string','in:drill,road'],
        ] + ($drill ? [
            'gate'=>['required','string',Rule::in(array_keys(MataraDrill::STARTS))],
        ] : [
            'lat'=>$coord, 'lng'=>$coord, 'consent'=>['required','accepted'],
        ]);
        // No redirects or flashed old input containing a location.
        if (array_diff_key($input, $rules) || Validator::make($input, $rules)->fails()) return $bad();
        [$status,$body] = ResourceRoute::suggest($input);
        if ($status === 200) {
            $current = $request->user()->fresh();
            abort_unless($current && $current->active && $current->hasVerifiedEmail()
                && $current->role?->code === $role, 403);
        }
        return response()->json($body, $status, self::HEADERS);
    }

    public function manage(Request $request)
    {
        $this->access($request,true);
        $key = $request->query('edit');
        $record = null;
        $history = [];
        if ($key !== null) {
            abort_unless(is_string($key) && preg_match('/^[A-Z0-9-]{1,40}$/D',$key),404);
            $record = ResourceDirectory::latest()->where('r.resource_key',$key)->first(['r.*']);
            abort_unless($record,404);
            $history = DB::table('resource_versions')->where('resource_key',$key)
                ->orderByDesc('revision')->get(['revision','active','approved','name','route_name','reviewed_at']);
        }
        return response()->view('finder.manager',
            ResourceManager::screen($request, $record, $history), 200, self::HEADERS);
    }

    public function deactivate(Request $request)
    {
        $this->access($request,true);
        $input = Validator::make($request->post(), [
            'resource_key'=>['required','string','regex:/^[A-Z0-9-]{1,40}$/D'],
            'revision'=>['required','integer','between:1,2147483646'],
            'confirmed'=>['required','accepted'],
        ])->validate();
        ResourceManager::deactivate((int)$request->user()->getKey(),
            $input['resource_key'], (int)$input['revision']);
        return to_route('routing.resources.manage')
            ->with('notice', 'Resource deactivated. Its version history is preserved.');
    }

    public function save(Request $request)
    {
        $this->access($request,true);
        $position = ['required','numeric','regex:/^-?\d{1,3}(?:\.\d{1,6})?$/D'];
        $data = $request->validate([
            'resource_key'=>['required','string','regex:/^[A-Z0-9-]{1,40}$/D'],
            'revision'=>['required','integer','between:0,2147483646'],
            'district_id'=>['required','integer','min:1',Rule::exists('districts','id')],
            'name'=>['required','string','max:120'],
            'description'=>['required','string','max:280'],
            'kind'=>['required','string',Rule::in(ResourceDirectory::TYPES)],
            'latitude'=>[...$position,'between:-85,85'],
            'longitude'=>[...$position,'between:-180,180'],
            'active'=>['required','boolean'],
            'route_name'=>['nullable','string','max:120'],
            'route_points'=>['nullable','string','max:2400'],
            'approve'=>['sometimes','boolean'],
        ]);
        ResourceDirectory::save((int)$request->user()->getKey(), $data);
        return to_route('routing.resources.manage',['edit'=>$data['resource_key']])
            ->with('notice','Version saved. '.(!empty($data['approve']) ? 'Route approved for display.' : 'No route published.'));
    }

    public function places(Request $request)
    {
        $this->access($request,true);
        $input = Validator::make($request->post(), [
            'places'=>['required','array','list','min:1','max:'.count(DirectoryPlaces::PLACES)],
            'places.*'=>['bail','string','distinct:strict',Rule::in(array_keys(DirectoryPlaces::PLACES))],
            'reviewed'=>['required','accepted'],
        ], ['places.required'=>'Choose at least one facility to publish.'])->validate();
        $count = DirectoryPlaces::publish((int)$request->user()->getKey(), $input['places']);
        return to_route('routing.resources.manage')
            ->with('notice', $count === 1 ? '1 facility published.' : $count.' facilities published.');
    }

    public function demo(Request $request)
    {
        $this->access($request,true);
        $made = ResourceDirectory::demo((int)$request->user()->getKey());
        return to_route('routing.resources.manage',['edit'=>'DEMO-MATARA-SHELTER'])
            ->with('notice',$made ? 'Matara examples added. Review the draft route below.' : 'Examples already exist. No records changed.');
    }
}
