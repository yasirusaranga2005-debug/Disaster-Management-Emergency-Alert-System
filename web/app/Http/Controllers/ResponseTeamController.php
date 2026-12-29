<?php

namespace App\Http\Controllers;

use App\Services\TeamDispatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResponseTeamController extends Controller
{
    public function __construct(private TeamDispatch $dispatch) {}

    public function index(Request $request)
    {
        $this->dispatch->actor($request, 'admin');
        $teams = $this->dispatch->teams();
        $editing = $request->has('edit');
        $edit = $editing ? $teams->firstWhere('id', $request->integer('edit')) : null;
        abort_if($editing && !$edit, 404);

        $authorities = DB::table('authorities as a')->join('districts as d','d.id','=','a.district_id')
            ->where('a.active', true)->where('d.active', true)->orderBy('d.name')->orderBy('a.name')
            ->get(['a.id','a.name','d.name as district']);
        $responders = $this->dispatch->users('responder')
            ->whereNotExists(function ($q) use ($edit) {
                $q->selectRaw('1')->from('team_members as m')->whereColumn('m.user_id','u.id')
                    ->whereNull('m.left_at');
                if ($edit) {
                    $q->where('m.team_id','<>',$edit->id);
                }
            })->orderBy('u.name')->get(['u.id','u.name']);

        /** @var \Illuminate\View\View $view */
        $view = view('teams.directory', compact('teams','edit','authorities','responders'));
        return response($request->header('X-DMEAS-Panel') === 'list' ? $view->fragment('list') : $view->render())
            ->header('Cache-Control','private, no-store');
    }

    public function save(Request $request)
    {
        $this->dispatch->actor($request, 'admin');
        $editing = $request->filled('team_id');
        $input = $request->validate([
            'active' => ['required','boolean'],
            'members' => ['sometimes','array','max:100'],
            'members.*' => ['integer','distinct','min:1'],
        ] + ($editing ? [
            'team_id' => ['required','integer','min:1'],
            'version' => ['required','integer','min:1'],
        ] : [
            'name' => ['required','string','max:120'],
            'authority_id' => ['required','integer','min:1'],
        ]));

        try {
            DB::transaction(function () use ($input,$editing,$request) {
                $this->dispatch->actor($request,'admin',true);
                $team = $editing ? $this->dispatch->lockedTeam((int) $input['team_id'],(int) $input['version']) : null;
                $authority = $team->authority_id ?? $input['authority_id'];
                $active = (bool) $input['active'];
                if ((!$editing || $active) && !DB::table('authorities as a')
                    ->join('districts as d','d.id','=','a.district_id')->where('a.id',$authority)
                    ->where('a.active',true)->where('d.active',true)->sharedLock()->first(['a.id'])) {
                    $this->dispatch->reject('Select an active authority in an active district.');
                }

                $ids = array_map('intval', $input['members'] ?? []);
                if ($active && !$ids) {
                    $this->dispatch->reject('An active team needs at least one responder.');
                }
                if ($ids) {
                    $this->dispatch->checkResponders($ids);
                }
                if ($editing) {
                    $teamId = $team->id;
                    DB::table('response_teams')->where('id',$teamId)
                        ->update(['active'=>$active,'version'=>$team->version+1]);
                } else {
                    $teamId = DB::table('response_teams')->insertGetId([
                        'authority_id'=>$authority,'name'=>trim($input['name']),'active'=>$active,
                    ]);
                }

                $current = $this->dispatch->roster($teamId)->sharedLock()->pluck('user_id')->all();
                $time = now('UTC')->format('Y-m-d H:i:s.u');
                $this->dispatch->roster($teamId)->whereNotIn('user_id',$ids)->update(['left_at'=>$time]);
                foreach (array_diff($ids,$current) as $userId) {
                    DB::table('team_members')->insert(['user_id'=>$userId,'team_id'=>$teamId,'joined_at'=>$time]);
                }
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            $this->dispatch->reject('Check for a duplicate team name or a responder already on another roster.');
        }

        return to_route('routing.teams')->with('notice','Team saved.');
    }
}