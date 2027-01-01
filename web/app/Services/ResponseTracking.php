<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ResponseTracking
{
    public const LABELS = ['Rescue team','Fire and rescue','Ambulance','Police','Medical team','Relief team'];
    public const TTL = 90;
    private const EMPTY_POINT = [
        'sender_id'=>null,'observed_at'=>null,'expires_at'=>null,'point_cipher'=>null,
    ];
    private const EMPTY_POST = [
        'service_label'=>null,'approved_step'=>null,'published_at'=>null,
    ];

    public function __construct(private TeamDispatch $dispatch) {}

    // Every view and write uses the same current assignment, verification and office.
    private function jobs(): Builder
    {
        return $this->dispatch->activeAssignments()
            ->join('referrals as r','r.id','=','job.referral_id')
            ->join('verifications as v','v.id','=','r.verification_id')
            ->join('incidents as i','i.id','=','v.incident_id')
            ->join('status_events as s','s.incident_id','=','i.id')
            ->join('response_teams as t','t.id','=','job.team_id')
            ->join('authorities as a','a.id','=','r.authority_id')
            ->join('officer_authorities as oa',fn($j)=>$j->on('oa.authority_id','=','a.id')->on('oa.user_id','=','job.officer_id'))
            ->join('users as owner','owner.id','=','job.officer_id')
            ->join('roles as role_owner','role_owner.id','=','owner.role_id')
            ->leftJoin('assignment_events as ev','ev.assignment_id','=','job.id')
            ->whereColumn('job.officer_id','v.officer_id')->whereColumn('r.routed_by','job.officer_id')
            ->whereColumn('job.officer_id','<>','i.reporter_id')->whereColumn('t.authority_id','a.id')
            ->whereColumn('a.district_id','i.district_id')
            ->where('v.decision','Verified')->where('t.active',true)->where('a.active',true)
            ->where('oa.active',true)->where('owner.active',true)->whereNotNull('owner.email_verified_at')
            ->where('role_owner.code','officer')
            ->whereIn('s.status',[...ResponseProgress::ROUTABLE,ResponseProgress::CONTROLLED])
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('status_events as ss')
                ->whereColumn('ss.incident_id','i.id')->whereColumn('ss.sequence_no','>','s.sequence_no'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('verifications as vv')
                ->whereColumn('vv.incident_id','i.id')->whereColumn('vv.revision','>','v.revision'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('assignment_events as ee')
                ->whereColumn('ee.assignment_id','job.id')->whereColumn('ee.sequence_no','>','ev.sequence_no'));
    }

    public function liveAssignment(int $id): ?object
    {
        return $this->jobs()->where('job.id', $id)->first(['job.team_id', 'job.officer_id']);
    }

    private function visible(string $role, int $id): Builder
    {
        $query = $this->jobs();
        if ($role === 'officer') return $query->where('job.officer_id',$id);
        abort_unless($role === 'responder',403);
        return $query->join('team_members as member','member.team_id','=','job.team_id')
            ->where('member.user_id',$id)->whereNull('member.left_at');
    }

    private static function local(string $utc): string
    {
        return CarbonImmutable::parse($utc,'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i:s');
    }

    private static function point(object $row, CarbonImmutable $now): ?array
    {
        if (!$row->point_cipher || !$row->valid_sender || $row->progress === 'Work complete'
            || $now->gte(CarbonImmutable::parse($row->expires_at,'UTC'))) return null;
        try {
            $p = json_decode(Crypt::decryptString($row->point_cipher),true,16,JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
        if (($p['assignment'] ?? null) !== (int)$row->id || ($p['sender'] ?? null) !== (int)$row->sender_id) return null;
        if (($p['source'] ?? null) === 'demo' && !ExampleReview::tools()) return null;
        return [
            'lat'=>$p['lat'],'lng'=>$p['lng'],'source'=>$p['source'],'accuracy'=>$p['accuracy'],
            'at'=>self::local($row->observed_at),
            'ttl'=>max(0,(int)floor($now->diffInSeconds(CarbonImmutable::parse($row->expires_at,'UTC'),false))),
        ];
    }

    public function snapshot(Request $request, string $role): array
    {
        $id = $this->dispatch->actor($request,$role);
        $jobs = $this->visible($role,$id)
            ->join('districts as d','d.id','=','i.district_id')
            ->join('disaster_categories as c','c.id','=','i.category_id')
            ->leftJoin('assignment_tracking as tr','tr.assignment_id','=','job.id')
            ->leftJoin('verified_zones as z','z.verification_id','=','v.id')
            ->select(['job.id','job.assigned_at','i.reference','d.name as district','c.name as category',
                't.name as team','a.name as office','s.status','v.radius_m','ev.progress','ev.sequence_no','ev.recorded_at',
                'tr.sender_id','tr.point_cipher','tr.expires_at','tr.observed_at','tr.point_version',
                'tr.publication_version','tr.service_label','tr.approved_step','tr.published_at'])
            ->selectRaw('COALESCE(z.centre_latitude,i.latitude) as lat, COALESCE(z.centre_longitude,i.longitude) as lng')
            ->selectSub($this->dispatch->users('responder')->join('team_members as m','m.user_id','=','u.id')
                ->whereColumn('m.team_id','job.team_id')->whereNull('m.left_at')->whereColumn('u.id','tr.sender_id')
                ->selectRaw('1')->limit(1),'valid_sender')
            ->orderByDesc('job.id')->get();
        $now = CarbonImmutable::now('UTC');
        $out = [];
        foreach ($jobs as $row) {
            $step = (int)$row->sequence_no;
            $mine = (int)$row->sender_id === $id;
            $point = ($role === 'officer' || $mine) ? self::point($row,$now) : null;
            $busy = $row->expires_at && $now->lt(CarbonImmutable::parse($row->expires_at,'UTC'));
            $entry = [
                'id'=>(string)$row->id,'reference'=>$row->reference,'district'=>$row->district,
                'category'=>$row->category,'team'=>$row->team,'office'=>$row->office,'status'=>$row->status,
                'lat'=>(float)$row->lat,'lng'=>(float)$row->lng,'radius'=>(int)$row->radius_m,
                'step'=>$step,'progress'=>$row->progress ?? 'Assigned',
                'at'=>self::local($row->recorded_at ?? $row->assigned_at),'point'=>$point,
            ];
            if ($role === 'officer') {
                $entry['revision'] = (int)$row->publication_version;
                $entry['published'] = $row->service_label && (int)$row->approved_step === $step ?
                    ['service'=>$row->service_label, 'at'=>self::local($row->published_at)] : null;
            } else {
                $entry['version'] = (int)$row->point_version;
                $entry['mine'] = $mine && $busy;
                $entry['occupied'] = !$mine && $busy;
            }
            $out[] = $entry;
        }
        return ['role'=>$role,'viewer'=>(string)$id,'jobs'=>$out];
    }

    // This query never selects a location, assignment identifier, staff name or free text.
    public function approved(array $references): array
    {
        if (!$references) return [];
        $updates = $this->jobs()->join('assignment_tracking as tr','tr.assignment_id','=','job.id')
            ->whereIn('i.reference',$references)->whereIn('tr.service_label',self::LABELS)
            ->whereNotNull('tr.published_at')->whereRaw('tr.approved_step = COALESCE(ev.sequence_no,0)')
            ->orderByDesc('tr.published_at')->orderByDesc('job.id')
            ->get(['i.reference','tr.service_label','tr.published_at','ev.sequence_no']);
        $public = [];
        foreach ($updates as $row) {
            $step = (int)$row->sequence_no;
            $public[$row->reference][] = [
                'service'=>$row->service_label,'progress'=>$step ? ResponseProgress::STEPS[$step-1] : 'Assigned',
                'approved'=>self::local($row->published_at),
            ];
        }
        return $public;
    }

    public function change(Request $request, string $assignment, string $action, array $input): void
    {
        $role = $action === 'publication' ? 'officer' : 'responder';
        $actor = $this->dispatch->actor($request,$role);
        $incident = $this->visible($role,$actor)->where('job.id',$assignment)->value('i.id');
        abort_unless($incident,404);
        DB::transaction(function () use ($request,$role,$incident,$actor,$assignment,$action,$input) {
            // Same lock order as release/progress. Do not bump the incident version on GPS updates.
            DB::table('response_versions')->where('incident_id',$incident)->lockForUpdate()->first();
            $this->dispatch->actor($request,$role,true);
            $job = $this->visible($role,$actor)->where('i.id',$incident)->where('job.id',$assignment)
                ->sharedLock()->first(['job.id','ev.sequence_no','ev.progress','i.latitude','i.longitude']);
            abort_unless($job,404);
            $row = DB::table('assignment_tracking')->where('assignment_id',$job->id)->lockForUpdate()->first();
            $now = CarbonImmutable::now('UTC');
            if ($action === 'publication') {
                abort_unless((int)$input['revision'] === (int)($row->publication_version ?? 0)
                    && (int)$input['step'] === (int)$job->sequence_no,409);
                $data = $input['action'] === 'withdraw' ? self::EMPTY_POST : [
                    'service_label'=>$input['service'],'approved_step'=>(int)$job->sequence_no,
                    'published_at'=>$now->format('Y-m-d H:i:s.u'),
                ];
                $data['publication_version'] = (int)$input['revision']+1;
            } else {
                abort_unless((int)$input['version'] === (int)($row->point_version ?? 0),409);
                $owned = $row && (int)$row->sender_id === $actor;
                $fresh = $row && $row->expires_at && $now->lt(CarbonImmutable::parse($row->expires_at,'UTC'));
                if ($action === 'stop') {
                    abort_unless($owned,409);
                    $data = self::EMPTY_POINT;
                } else {
                    abort_if($job->progress === 'Work complete' || ($fresh && !$owned),409);
                    if ($input['intent'] === 'refresh') abort_unless($fresh && $owned,409);
                    $demo = $input['source'] === 'demo';
                    if ($demo) {
                        abort_unless(ExampleReview::tools(),403);
                        [$dy,$dx] = [[.009,-.015],[.005,-.008],[.0006,-.0008]][(int)$input['sample']];
                        $lat = (float)$job->latitude+$dy;
                        $lng = (float)$job->longitude+$dx;
                    } else {
                        $lat = (float)$input['latitude'];
                        $lng = (float)$input['longitude'];
                    }
                    abort_unless(is_finite($lat) && is_finite($lng) && abs($lat)<=85 && abs($lng)<=180,422);
                    $data = [
                        'sender_id'=>$actor,'observed_at'=>$now->format('Y-m-d H:i:s.u'),
                        'expires_at'=>$now->addSeconds(self::TTL)->format('Y-m-d H:i:s.u'),
                        'point_cipher'=>Crypt::encryptString(json_encode([
                            'assignment'=>(int)$job->id,'sender'=>$actor,'lat'=>round($lat,6),'lng'=>round($lng,6),
                            'source'=>$input['source'],'accuracy'=>$demo ? null : (int)ceil($input['accuracy']),
                        ],JSON_THROW_ON_ERROR)),
                    ];
                }
                $data['point_version'] = (int)$input['version']+1;
            }
            $table = DB::table('assignment_tracking');
            if ($row) $table->where('assignment_id',$job->id)->update($data);
            else $table->insert($data+['assignment_id'=>$job->id]);
            LiveUpdates::after($action === 'publication' ? 'publication' : 'tracking', (int)$job->id);
        },3);
    }

    public static function clear(int $job, bool $complete): void
    {
        // Called inside the existing team progress and release transactions.
        if (LiveUpdates::enabled() && DB::table('assignment_tracking')->where('assignment_id', $job)
            ->whereNotNull('published_at')->exists()) {
            LiveUpdates::after('withdrawn');
        }
        $data = self::EMPTY_POST + ['publication_version'=>DB::raw('publication_version + 1')];
        if ($complete) $data += self::EMPTY_POINT + ['point_version'=>DB::raw('point_version + 1')];
        DB::table('assignment_tracking')->where('assignment_id',$job)->update($data);
    }

    public static function purge(): int
    {
        return DB::table('assignment_tracking')->where('expires_at','<=',now('UTC')->format('Y-m-d H:i:s.u'))
            ->update(self::EMPTY_POINT + ['point_version'=>DB::raw('point_version + 1')]);
    }
}
