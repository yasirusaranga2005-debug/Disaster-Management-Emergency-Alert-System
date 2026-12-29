<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamDispatch
{
    public function users(string $role): Builder
    {
        return DB::table('users as u')->join('roles as role', 'role.id', '=', 'u.role_id')
            ->where('role.code', $role)->where('u.active', true)->whereNotNull('u.email_verified_at');
    }

    public function actor(Request $request, string $role, bool $lock = false): int
    {
        $id = (int) $request->user()->getKey();
        $q = $this->users($role)->where('u.id', $id);
        if ($lock) {
            $q->sharedLock();
        }
        abort_unless($q->first(['u.id']), 403);
        return $id;
    }

    public function activeAssignments(): Builder
    {
        return DB::table('assignments as job')
            ->leftJoin('assignment_releases as stop', 'stop.assignment_id', '=', 'job.id')
            ->whereNull('stop.id');
    }

    public function roster(int $team): Builder
    {
        return DB::table('team_members')->where('team_id', $team)->whereNull('left_at');
    }

    // One live membership per responder. Closed membership intervals remain available for history.
    public function teams(?Collection $authorityIds = null, ?int $teamId = null): Collection
    {
        $teams = DB::table('response_teams as t')
            ->join('authorities as a', 'a.id', '=', 't.authority_id')
            ->join('districts as d', 'd.id', '=', 'a.district_id')
            ->when($teamId !== null,fn ($q) => $q->where('t.id',$teamId))
            ->when($authorityIds !== null, fn ($q) => $q->whereIn('a.id', $authorityIds))
            ->orderBy('a.name')->orderBy('t.name')
            ->get(['t.*','a.name as authority','a.active as enabled','d.name as district','d.active as open_district']);
        $ids = $teams->pluck('id');
        $members = DB::table('team_members as m')->join('users as u', 'm.user_id', '=', 'u.id')
            ->join('roles as role', 'role.id', '=', 'u.role_id')
            ->whereIn('m.team_id', $ids)->whereNull('m.left_at')->orderBy('u.name')
            ->get(['m.team_id','u.id','u.name','u.active','u.email_verified_at','role.code'])
            ->groupBy('team_id');
        $jobs = $this->activeAssignments()->whereIn('job.team_id', $ids)->pluck('job.id','job.team_id');
        foreach ($teams as $team) {
            $team->members = $members->get($team->id, collect());
            $team->job = $jobs->get($team->id);
            $valid = $team->members->isNotEmpty() && $team->members->every(
                fn ($u) => $u->active && $u->email_verified_at && $u->code === 'responder'
            );
            $team->state = match (true) {
                $team->job !== null => 'Busy',
                !$team->active => 'Inactive',
                !$team->enabled || !$team->open_district => 'Authority unavailable',
                !$valid => 'Check members',
                default => 'Available',
            };
        }
        return $teams;
    }

    // Show earlier referrals only to their verifying and referring officer.
    public function referrals(int $officer): Builder
    {
        return DB::table('referrals as r')
            ->join('verifications as v', 'v.id', '=', 'r.verification_id')
            ->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->join('authorities as a', 'a.id', '=', 'r.authority_id')
            ->join('districts as d', 'd.id', '=', 'i.district_id')
            ->join('disaster_categories as c', 'c.id', '=', 'i.category_id')
            ->where('r.routed_by', $officer)->where('v.officer_id', $officer)
            ->where('i.reporter_id', '<>', $officer);
    }

    // The listing and the write transaction use exactly the same eligibility rules.
    public function eligible(int $officer): Builder
    {
        return $this->referrals($officer)
            ->join('routing_rules as rule', fn ($join) => $join
                ->on('rule.authority_id', '=', 'a.id')->on('rule.category_id', '=', 'i.category_id'))
            ->join('officer_authorities as oa', 'oa.authority_id', '=', 'a.id')
            ->where('oa.user_id', $officer)->where('oa.active', true)
            ->where('rule.active', true)->where('d.active', true)->where('c.active', true)
            ->where('a.active', true)->whereColumn('i.district_id', 'a.district_id')
            ->where('v.decision', 'Verified')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as newer')
                ->whereColumn('newer.incident_id', 'v.incident_id')->whereColumn('newer.revision', '>', 'v.revision'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('status_events as s')
                ->whereColumn('s.incident_id','i.id')->whereIn('s.status',ResponseProgress::ROUTABLE)
                ->whereNotExists(fn ($later) => $later->selectRaw('1')->from('status_events as newer_status')
                    ->whereColumn('newer_status.incident_id','i.id')
                    ->whereColumn('newer_status.sequence_no','>','s.sequence_no')));
    }

    public function reject(string $message): never
    {
        throw ValidationException::withMessages(['dispatch' => $message]);
    }

    public function lockedTeam(int $id, int $version): object
    {
        $team = DB::table('response_teams')->where('id', $id)->lockForUpdate()->first();
        abort_unless($team, 404);
        if ((int) $team->version !== $version) {
            $this->reject('The team has changed. Review its current details and try again.');
        }
        if ($this->activeAssignments()->where('job.team_id', $id)->sharedLock()->first(['job.id'])) {
            $this->reject('The team already has an active assignment.');
        }
        return $team;
    }

    public function checkResponders(array $ids): void
    {
        if (!$ids || $this->users('responder')->whereIn('u.id', $ids)
            ->orderBy('u.id')->sharedLock()->get(['u.id'])->count() !== count($ids)) {
            $this->reject('Select active, email-verified emergency responders only.');
        }
    }
}