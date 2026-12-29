<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IncidentCommunication
{
    public function __construct(private TeamDispatch $dispatch) {}

    private function cases(bool $allowClosed=false): Builder
    {
        $statuses = [...ResponseProgress::ROUTABLE, ResponseProgress::CONTROLLED];
        if ($allowClosed) $statuses[] = 'Closed';
        return DB::table('verifications as v')
            ->join('incidents as i','i.id','=','v.incident_id')
            ->join('districts as d','d.id','=','i.district_id')
            ->join('disaster_categories as c','c.id','=','i.category_id')
            ->join('status_events as s','s.incident_id','=','i.id')
            ->whereColumn('v.officer_id','<>','i.reporter_id')->where('v.decision','Verified')
            ->whereIn('s.status',$statuses)
            ->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('verifications as next_v')
                ->whereColumn('next_v.incident_id','i.id')->whereColumn('next_v.revision','>','v.revision'))
            ->whereNotExists(fn ($q)=>$q->selectRaw('1')->from('status_events as next_s')
                ->whereColumn('next_s.incident_id','i.id')->whereColumn('next_s.sequence_no','>','s.sequence_no'));
    }

    private function offices(int $actor, bool $receiving=false): Builder
    {
        return $this->cases($receiving)
            ->join('referrals as r','r.verification_id','=','v.id')
            ->join('authorities as a','a.id','=','r.authority_id')
            ->join('officer_authorities as oa','oa.authority_id','=','a.id')
            ->whereColumn('r.routed_by','v.officer_id')->whereColumn('a.district_id','i.district_id')
            ->where('a.active',true)->where('oa.active',true)
            ->where('oa.user_id',$actor)->where('i.reporter_id','<>',$actor)
            ->when(!$receiving,fn($q)=>$q->where('v.officer_id',$actor));
    }

    // Each active assignment is its own room, even if a team is assigned again later.
    private function jobs(int $actor, string $role): Builder
    {
        $q = $this->cases()
            ->join('referrals as r','r.verification_id','=','v.id')
            ->join('authorities as a','a.id','=','r.authority_id')
            ->join('assignments as j','j.referral_id','=','r.id')
            ->join('response_teams as t','t.id','=','j.team_id')
            ->join('users as o','o.id','=','j.officer_id')
            ->join('roles as oc','oc.id','=','o.role_id')
            ->join('officer_authorities as oa',fn($join)=>$join
                ->on('oa.authority_id','=','a.id')->on('oa.user_id','=','o.id'))
            ->leftJoin('assignment_releases as rel','rel.assignment_id','=','j.id')
            ->whereNull('rel.id')->where('t.active',true)->where('a.active',true)->where('oa.active',true)
            ->where('o.active',true)->whereNotNull('o.email_verified_at')->where('oc.code','officer')
            ->whereColumn('t.authority_id','a.id')->whereColumn('i.district_id','a.district_id')
            ->whereColumn('r.routed_by','v.officer_id')->whereColumn('j.officer_id','v.officer_id');
        if ($role === 'responder') {
            return $q->join('team_members as m','m.team_id','=','t.id')
                ->where('m.user_id',$actor)->whereNull('m.left_at');
        }
        return $q->where('j.officer_id',$actor);
    }

    public function rooms(int $actor, string $role): array
    {
        if ($role === 'civilian') return [];
        return $this->jobs($actor,$role)->orderByDesc('j.id')
            ->get(['j.id','t.name','a.name as office','i.reference','c.name as category','d.name as district'])
            ->map(fn($j)=>['id'=>(string)$j->id,'team'=>$j->name,'office'=>$j->office,'reference'=>$j->reference,
                'area'=>$j->category.' · '.$j->district])->all();
    }

    public function choices(int $actor, array $rooms): array
    {
        $out = [];
        foreach ($rooms as $job) {
            $out[]=['target'=>'team:'.$job['id'],'label'=>'Assigned team · '.$job['team'].' · '.$job['reference']];
        }
        $offices = $this->offices($actor)->whereExists(fn($q)=>$q->selectRaw('1')->from('officer_authorities as recipients')
            ->join('users as u','u.id','=','recipients.user_id')->join('roles as rc','rc.id','=','u.role_id')
            ->whereColumn('recipients.authority_id','a.id')->where('recipients.active',true)
            ->where('u.active',true)->whereNotNull('u.email_verified_at')->where('rc.code','officer')
            ->where('u.id','<>',$actor)->whereColumn('u.id','<>','i.reporter_id'))
            ->orderByDesc('r.id')->get(['r.id','a.name','i.reference']);
        foreach ($offices as $office) {
            $out[]=['target'=>'office:'.$office->id,'label'=>'Linked officers · '.$office->name.' · '.$office->reference];
        }
        $alerts = $this->cases()->where('v.officer_id',$actor)
            ->whereExists(fn($q)=>$q->selectRaw('1')->from('local_alerts as la')
                ->join('users as u','u.id','=','la.user_id')->join('roles as rc','rc.id','=','u.role_id')
                ->whereColumn('la.verification_id','v.id')->where('rc.code','civilian')
                ->where('u.active',true)->whereNotNull('u.email_verified_at'))
            ->orderByDesc('v.id')->get(['v.id','c.name','d.name as district','i.reference']);
        foreach ($alerts as $alert) {
            $out[]=['target'=>'civilian:'.$alert->id,'label'=>'Civilian alert recipients · '.$alert->name.' · '.$alert->district.' · '.$alert->reference];
        }
        return $out;
    }

    // A receipt is necessary but never sufficient. Recheck live membership and
    // account permissions for the badge, each page, polling and read actions.
    public function visible(int $actor, string $role): Builder
    {
        $q=DB::table('communication_receipts as x')
            ->join('communication_posts as p','p.id','=','x.post_id')
            ->where('x.user_id',$actor)->where('x.recipient_role',$role);
        if ($role === 'civilian') {
            return $q->where('p.channel','civilian')
                ->whereIn('p.verification_id',LocalAlerts::feed($actor)->select('v.id'));
        }
        if ($role === 'responder') {
            return $q->whereIn('p.channel',['chat','team'])
                ->whereIn('p.assignment_id',$this->jobs($actor,$role)->select('j.id'))
                ->whereIn('x.membership_id', DB::table('team_members')->where('user_id',$actor)
                    ->whereNull('left_at')->select('id'));
        }
        abort_unless($role === 'officer',403);
        return $q->where(function ($can) use ($actor,$role) {
            $can->whereIn('p.assignment_id',$this->jobs($actor,$role)->select('j.id'))
                ->orWhereIn('p.referral_id',$this->offices($actor,true)->select('r.id'))
                ->orWhere(function($q) use ($actor) {
                    $q->where('p.channel','civilian')->where('p.author_id',$actor)
                        ->whereIn('p.verification_id',$this->cases(true)->where('v.officer_id',$actor)->select('v.id'));
                });
        });
    }

    private function audience(int $actor,string $role,string $channel,int $target): array
    {
        $people=[];
        if ($channel === 'chat' || $channel === 'team') {
            $job = $this->jobs($actor,$role)->where('j.id',$target)->sharedLock()
                ->first(['j.team_id','j.officer_id','v.id']);
            abort_unless($job,404);
            $people[(int)$job->officer_id]=['officer',null];
            $members=$this->dispatch->users('responder')->join('team_members as m','m.user_id','=','u.id')
                ->where('m.team_id',$job->team_id)->whereNull('m.left_at')->orderBy('u.id')
                ->sharedLock()->get(['u.id','m.id as membership']);
            foreach ($members as $m) $people[(int)$m->id]=['responder',$m->membership];
            abort_unless(isset($people[$actor]),404);
            $verification = $job->id;
        } elseif ($channel === 'office') {
            $office=$this->offices($actor)->where('r.id',$target)->sharedLock()
                ->first(['r.authority_id','v.id','i.reporter_id']);
            abort_unless($office,404);
            $verification=$office->id;
            $ids=$this->dispatch->users('officer')->join('officer_authorities as oa','oa.user_id','=','u.id')
                ->where('oa.authority_id',$office->authority_id)->where('oa.active',true)
                ->where('u.id','<>',$office->reporter_id)->orderBy('u.id')->sharedLock()->pluck('u.id');
            foreach ($ids as $id) $people[(int)$id]=['officer',null];
        } else {
            $case=$this->cases()->where('v.officer_id',$actor)->where('v.id',$target)->sharedLock()->first(['v.id']);
            abort_unless($case,404);
            $verification=$case->id;
            $ids=$this->dispatch->users('civilian')->join('local_alerts as la','la.user_id','=','u.id')
                ->where('la.verification_id',$verification)->orderBy('u.id')->sharedLock()->pluck('u.id');
            $people[$actor]=['officer',null];
            foreach ($ids as $id) $people[(int)$id]=['civilian',null];
        }
        if (count($people)<2) throw ValidationException::withMessages(['target'=>'No other eligible recipients. Refresh the audience list.']);
        return [$verification,$people];
    }

    public function send(int $actor,string $role,array $input): bool
    {
        [$channel,$id]=explode(':',$input['target']);
        abort_unless($role==='officer' || ($role==='responder' && $channel==='chat'),403);
        $target=(int)$id;
        $key=strtolower($input['request_key']);
        $replay = function () use ($actor,$key,$channel,$target,$input) {
            $row=DB::table('communication_posts')->where('author_id',$actor)->where('request_key',$key)->first();
            if (!$row) return false;
            $to = $row->assignment_id ?? $row->referral_id ?? $row->verification_id;
            abort_unless($row->channel===$channel && (int)$to===$target && $row->body===$input['body'],409);
            return true;
        };
        try {
            return DB::transaction(function () use ($actor,$role,$channel,$target,$input,$key,$replay) {
                abort_unless($this->dispatch->users($role)->where('u.id',$actor)->sharedLock()->first(['u.id']),403);
                [$verification,$people]=$this->audience($actor,$role,$channel,$target);
                if ($replay()) return false;
                $now=now('UTC')->format('Y-m-d H:i:s.u');
                $post=DB::table('communication_posts')->insertGetId([
                    'channel'=>$channel,'request_key'=>$key,'verification_id'=>$verification,
                    'assignment_id'=>in_array($channel,['chat','team'],true)?$target:null,
                    'referral_id'=>$channel==='office'?$target:null,
                    'author_id'=>$actor,'author_role'=>$role,'body'=>$input['body'],'sent_at'=>$now,
                ]);
                $rows=[];
                foreach ($people as $uid=>[$code,$membership]) {
                    $rows[]=['user_id'=>$uid,'post_id'=>$post,'recipient_role'=>$code,'membership_id'=>$membership,
                        'read_at'=>$uid===$actor?$now:null];
                }
                foreach (array_chunk($rows,150) as $chunk) DB::table('communication_receipts')->insert($chunk);
                LiveUpdates::after('post', (int)$post);
                return true;
            },3);
        } catch (UniqueConstraintViolationException $e) {
            if (!$replay()) throw $e;
            return false;
        }
    }
}
