<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ResponseProgress
{
    public const STEPS = ['Acknowledged', 'En route', 'On scene', 'Work complete'];
    public const DISPATCHED = 'Emergency Response Dispatched';
    public const CONTROLLED = 'Situation Under Control';
    public const ROUTABLE = ['Verified', 'Under Investigation', self::DISPATCHED, 'Area Evacuated'];

    public function __construct(private TeamDispatch $dispatch) {}

    public static function next(int $completed): ?string
    {
        return self::STEPS[$completed] ?? null;
    }

    // Incident status belongs to the verifying officer. Team events never set it automatically.
    public static function options(string $status, bool $active): array
    {
        return match ($status) {
            'Verified' => $active ? ['Under Investigation',self::DISPATCHED] : ['Under Investigation'],
            'Under Investigation' => $active ? [self::DISPATCHED] : [self::CONTROLLED],
            self::DISPATCHED => ['Area Evacuated',self::CONTROLLED],
            'Area Evacuated' => [self::CONTROLLED],
            self::CONTROLLED => $active ? [] : ['Closed'],
            default => [],
        };
    }

    // First statement inside every response transaction. The counter serializes changes
    // across all referrals for one incident, without updating the original incident.
    public static function touch(int $incident, ?int $expected = null): void
    {
        DB::table('response_versions')->insertOrIgnore(['incident_id'=>$incident,'version'=>0]);
        $updated = DB::table('response_versions')->where('incident_id',$incident)
            ->when($expected !== null,fn ($q) => $q->where('version',$expected))
            ->increment('version');
        abort_unless($updated === 1,409,'The response changed. Review the current situation first.');
    }

    public static function incidentForJob(string $assignment, ?int $officer): int
    {
        $id = DB::table('assignments as j')->join('referrals as r','r.id','=','j.referral_id')
            ->join('verifications as v','v.id','=','r.verification_id')
            ->where('j.id',$assignment)
            ->when($officer !== null,fn ($q) => $q->where('j.officer_id',$officer))->value('v.incident_id');
        abort_unless($id,404);
        return $id;
    }

    public function ongoing(): Builder
    {
        return $this->dispatch->activeAssignments()
            ->join('referrals as r','r.id','=','job.referral_id')
            ->join('verifications as v','v.id','=','r.verification_id');
    }

    public function currentJobs(int $id): Builder
    {
        return $this->ongoing()
            ->join('team_members as m','m.team_id','=','job.team_id')
            ->join('response_teams as t','t.id','=','job.team_id')
            ->join('authorities as a','a.id','=','r.authority_id')
            ->join('incidents as i','i.id','=','v.incident_id')
            ->join('districts as d','d.id','=','i.district_id')
            ->join('disaster_categories as c','c.id','=','i.category_id')
            ->join('status_events as s','s.incident_id','=','i.id')
            ->where('m.user_id',$id)->whereNull('m.left_at')
            ->whereColumn('a.id','t.authority_id')->where('t.active',true)
            ->where('v.decision','Verified')->whereColumn('job.officer_id','v.officer_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as newer')
                ->whereColumn('newer.incident_id','v.incident_id')->whereColumn('newer.revision','>','v.revision'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('status_events as later')
                ->whereColumn('later.incident_id','s.incident_id')->whereColumn('later.sequence_no','>','s.sequence_no'))
            ->whereIn('s.status',[...self::ROUTABLE,self::CONTROLLED]);
    }

    private function addHistory(Collection $jobs): void
    {
        $events = DB::table('assignment_events')->whereIn('assignment_id',$jobs->pluck('id'))
            ->orderBy('sequence_no')->get(['assignment_id','sequence_no','progress','recorded_at'])
            ->groupBy('assignment_id');
        foreach ($jobs as $job) {
            $job->events = $events->get($job->id,collect());
            $job->progress = $job->events->last()?->progress ?? 'Assigned';
            $job->next = self::next($job->events->count());
        }
    }

    public function inbox(int $id): array
    {
        $teamId = DB::table('team_members')->where('user_id',$id)->whereNull('left_at')->value('team_id');
        $team = null;
        if ($teamId) {
            $team = $this->dispatch->teams(null,(int)$teamId)->first();
            // Recheck membership. Only the current roster's display names are shown.
            if (!$team || !$team->members->contains('id',$id)) {
                $team = null;
            } else {
                $team->members = $team->members->filter(fn ($u) =>
                    $u->active && $u->email_verified_at && $u->code === 'responder');
            }
        }
        $jobs = $team ? $this->currentJobs($id)->where('job.team_id',$teamId)->get([
            'job.id','i.reference','i.title','i.landmark','i.latitude','i.longitude',
            'd.name as district','c.name as category','v.confirmed_severity','v.radius_m',
            'job.assigned_at','s.status',
        ]) : collect();
        $this->addHistory($jobs);
        return ['team'=>$team,'jobs'=>$jobs,'viewer'=>$id,'steps'=>self::STEPS];
    }

    // Read each incident once per page, even when several authorities are involved.
    public function decorate(Collection $rows): void
    {
        $ids = $rows->pluck('incident_id')->unique();
        $this->addHistory($rows->pluck('history')->collapse());
        $versions = DB::table('response_versions')->whereIn('incident_id',$ids)->pluck('version','incident_id');
        $timeline = DB::table('status_events')->whereIn('incident_id',$ids)->orderBy('sequence_no')
            ->get(['incident_id','sequence_no','status','recorded_at'])->groupBy('incident_id');
        $busy = $this->ongoing()->whereIn('v.incident_id',$ids)->pluck('v.incident_id');
        $latest = DB::table('verifications')->whereIn('incident_id',$ids)->groupBy('incident_id')
            ->selectRaw('incident_id, MAX(revision) AS last_revision')->pluck('last_revision','incident_id');
        foreach ($rows as $r) {
            $id = $r->incident_id;
            $r->timeline = $timeline->get($id,collect());
            $r->situation = $r->timeline->last()?->status ?? 'Unavailable';
            $r->responseVersion = (int)$versions->get($id,0);
            $r->live = $busy->contains($id);
            $r->current = (int)$latest->get($id) === (int)$r->revision &&
                in_array($r->situation,[...self::ROUTABLE,self::CONTROLLED],true);
            $r->choices = $r->current ? self::options($r->situation,$r->live) : [];
        }
    }
}