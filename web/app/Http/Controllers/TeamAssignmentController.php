<?php

namespace App\Http\Controllers;

use App\Services\TeamDispatch;
use App\Services\ResponseProgress;
use App\Services\OfficerIncidentList;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamAssignmentController extends Controller
{
    public function __construct(private TeamDispatch $dispatch) {}

    public function index(Request $request, ResponseProgress $progress)
    {
        $id = $this->dispatch->actor($request,'officer');
        $source = $this->dispatch->referrals($id)
            ->leftJoin('status_events as s', 's.incident_id', '=', 'i.id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('status_events as later')
                ->whereColumn('later.incident_id', 'i.id')->whereColumn('later.sequence_no', '>', 's.sequence_no'));
        $filters = OfficerIncidentList::read($request, $source);
        $incidentIds = $filters['pager']->getCollection()->pluck('incident_id');
        $referrals = $this->dispatch->referrals($id)->whereIn('i.id', $incidentIds)
            ->orderByDesc('v.revision')->orderByDesc('r.id')->get([
                'r.id','r.routed_at','v.id as verification_id','v.incident_id','v.revision',
                'i.title','i.reference','d.name as district','c.name as category','v.confirmed_severity',
                'a.id as authority_id','a.name as authority','a.version as authority_version',
            ]);
        $ids = $referrals->pluck('id');
        $eligible = $this->dispatch->eligible($id)->whereIn('r.id',$ids)->pluck('r.id');
        $teams = $this->dispatch->teams($referrals->pluck('authority_id'))->groupBy('authority_id');
        $jobs = DB::table('assignments as j')->join('response_teams as t','t.id','=','j.team_id')
            ->leftJoin('assignment_releases as x','x.assignment_id','=','j.id')
            ->whereIn('j.referral_id',$ids)->where('j.officer_id',$id)->orderByDesc('j.id')
            ->get(['j.id','j.referral_id','j.assigned_at','t.name','x.released_at'])->groupBy('referral_id');

        foreach ($referrals as $r) {
            $r->eligible = $eligible->contains($r->id);
            $r->available = $teams->get($r->authority_id,collect())->where('state','Available');
            $r->history = $jobs->get($r->id,collect());
        }

        $progress->decorate($referrals);

        /** @var \Illuminate\View\View $view */
        $view = view('routing.incident-list', $filters + [
            'board' => true, 'groups' => $referrals->groupBy('incident_id'),
        ]);
        return response($request->header('X-DMEAS-Panel') === 'list' ? $view->fragment('list') : $view->render())
            ->header('Cache-Control','private, no-store');
    }

    public function assign(Request $request, string $referral)
    {
        $id = $this->dispatch->actor($request,'officer');
        $incident = $this->dispatch->referrals($id)->where('r.id',$referral)->value('i.id');
        abort_unless($incident,404);
        $input = $request->validate([
            'team_id'=>['required','integer','min:1'],
            'version'=>['required','integer','min:1'],
            'authority_version'=>['required','integer','min:1'],
        ]);

        try {
            DB::transaction(function () use ($request,$input,$referral,$incident) {
                ResponseProgress::touch($incident);
                $actor = $this->dispatch->actor($request,'officer',true);
                // Hold the team lock while checking its roster, availability and routing.
                $team = $this->dispatch->lockedTeam((int) $input['team_id'],(int) $input['version']);
                $route = $this->dispatch->eligible($actor)
                    ->where('r.id',$referral)->where('a.id',$team->authority_id)
                    ->where('a.version',$input['authority_version'])->sharedLock()->first(['r.id']);
                if (!$team->active || !$route) {
                    $this->dispatch->reject('The team or referral is no longer eligible. Check the routing rules and current report status.');
                }
                $members = $this->dispatch->roster($team->id)->sharedLock()->pluck('user_id')->all();
                $this->dispatch->checkResponders($members);

                \App\Services\LiveUpdates::after('team', (int)$team->id, (int)$actor);
                DB::table('assignments')->insert([
                    'referral_id'=>$route->id,'team_id'=>$team->id,'officer_id'=>$actor,
                    'team_version'=>$team->version,'assigned_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
                DB::table('response_teams')->where('id',$team->id)->increment('version');
            },3);
        } catch (UniqueConstraintViolationException $e) {
            $this->dispatch->reject('This team was already assigned. Check its current assignment.');
        }

        return back()->with('notice','Team assigned in DMEAS. No external notice was sent.');
    }

    public function release(Request $request, string $assignment)
    {
        $admin = $request->user()->role?->code === 'admin';
        $role = $admin ? 'admin' : 'officer';
        $actor = $this->dispatch->actor($request,$role);
        $incident = ResponseProgress::incidentForJob($assignment,$admin ? null : $actor);
        DB::transaction(function () use ($request,$assignment,$admin,$role,$incident) {
            ResponseProgress::touch($incident);
            $actor = $this->dispatch->actor($request,$role,true);
            $job = DB::table('assignments')->where('id',$assignment)
                ->when(!$admin, fn ($q) => $q->where('officer_id',$actor))->first();
            abort_unless($job,404);
            $team = DB::table('response_teams')->where('id',$job->team_id)->lockForUpdate()->first();
            abort_unless($team,404);
            // An old Release button can only release that exact assignment.
            if (!$this->dispatch->activeAssignments()->where('job.id',$job->id)->sharedLock()->first(['job.id'])) {
                $this->dispatch->reject('This assignment was already released.');
            }
            \App\Services\LiveUpdates::after('team', (int)$team->id, (int)$job->officer_id);
            DB::table('assignment_releases')->insert([
                'assignment_id'=>$job->id,'released_by'=>$actor,'released_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            \App\Services\ResponseTracking::clear((int)$job->id,true);
            DB::table('response_teams')->where('id',$team->id)->increment('version');
        },3);

        return back()->with('notice','Team released. The incident status has not changed.');
    }

    public function mine(Request $request, ResponseProgress $progress)
    {
        $id = $this->dispatch->actor($request,'responder');
        return response()->view('teams.current',$progress->inbox($id))
            ->header('Cache-Control','private, no-store');
    }
}