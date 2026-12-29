<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonitoringTimeline
{
    public const ACTIONS = MonitoringLog::ACCOUNT + [
        'correction'=>'Correction appended',
        'catalogue'=>'Reporting list changed',
        'reported'=>'Report submitted', 'verified'=>'Report verified', 'rejected'=>'Report rejected',
        'state'=>'Status changed', 'referred'=>'Authority referral', 'receipt'=>'Receipt confirmed',
        'assigned'=>'Team assigned', 'progress'=>'Team progress', 'released'=>'Team released',
        'message'=>'Message sent', 'announcement'=>'Announcement published',
    ];

    // Read existing append-only history at its original timestamp. Do not replay business events.
    private function activity(string $from, string $until, string $action): Builder
    {
        $account = DB::table('audit_logs')->selectRaw('id AS event_id, actor_id, action AS action_key,
                recorded_at AS event_time, subject_id, NULL AS reference, NULL AS detail')
            ->where('recorded_at','>=',$from)->where('recorded_at','<',$until);
        if (isset(MonitoringLog::ACCOUNT[$action])) return $account->where('action',$action);

        // Static SQL only. Times, filter text and action keys from the browser are always bound.
        $sources = [
            ['incident_corrections as h','h.id','h.officer_id','h.recorded_at','h.incident_id',"'correction'",'NULL',['correction']],
            ['status_events as s','s.id','s.actor_id','s.recorded_at','s.incident_id',
                "CASE s.status WHEN 'Reported' THEN 'reported' WHEN 'Verified' THEN 'verified'
                 WHEN 'Rejected' THEN 'rejected' ELSE 'state' END", 's.status', ['reported','verified','rejected','state']],
            ['referrals as r','r.id','r.routed_by','r.routed_at','v.incident_id',"'referred'",'NULL',['referred']],
            ['referral_receipts as c','c.referral_id','c.acknowledged_by','c.acknowledged_at','v.incident_id',"'receipt'",'NULL',['receipt']],
            ['assignments as a','a.id','a.officer_id','a.assigned_at','v.incident_id',"'assigned'",'NULL',['assigned']],
            ['assignment_events as p','p.id','p.responder_id','p.recorded_at','v.incident_id',"'progress'",'p.progress',['progress']],
            ['assignment_releases as x','x.id','x.released_by','x.released_at','v.incident_id',"'released'",'NULL',['released']],
            ['communication_posts as m','m.id','m.author_id','m.sent_at','v.incident_id',
                "CASE m.channel WHEN 'chat' THEN 'message' ELSE 'announcement' END",'NULL',['message','announcement']],
        ];
        $result = $action === '' ? $account : null;
            if ($action === '' || $action === 'catalogue') {
                $changes = DB::table('catalogue_changes')->selectRaw("id AS event_id, actor_id, 'catalogue' AS action_key,
                recorded_at AS event_time, NULL AS subject_id, NULL AS reference, NULL AS detail")
                ->where('recorded_at','>=',$from)->where('recorded_at','<',$until);
                 $result = $result ? $result->unionAll($changes) : $changes;
        }
        foreach ($sources as [$table,$id,$actor,$time,$incident,$code,$detail,$actions]) {
            if ($action !== '' && !in_array($action,$actions,true)) continue;
            $part = DB::table($table);
            $alias = substr($table,-1);
            if (in_array($alias,['p','x'],true)) $part->join('assignments as a','a.id','=',"$alias.assignment_id");
            if (in_array($alias,['p','x','a','c'],true)) {
                $part->join('referrals as r','r.id','=',$alias === 'c' ? 'c.referral_id' : 'a.referral_id');
            }
            if ($incident === 'v.incident_id') {
                $part->join('verifications as v','v.id','=',$alias === 'm' ? 'm.verification_id' : 'r.verification_id');
            }
            if ($detail !== 'NULL' && DB::getDriverName() === 'mysql') {
                $detail = "CONVERT($detail USING utf8mb4) COLLATE utf8mb4_unicode_ci";
            }
            $part->join('incidents as i','i.id','=',$incident)
                ->where($time,'>=',$from)->where($time,'<',$until)
                ->selectRaw("$id AS event_id, $actor AS actor_id, $code AS action_key,
                    $time AS event_time, NULL AS subject_id, i.reference, $detail AS detail");
            $result = $result ? $result->unionAll($part) : $part;
        }
        return $result;
    }

    public function page(array $f): array
    {
        $from = CarbonImmutable::parse($f['from'],'Asia/Colombo')->utc()->toDateTimeString();
        $until = CarbonImmutable::parse($f['to'],'Asia/Colombo')->addDay()->utc()->toDateTimeString();
        $errors = $f['tab'] === 'errors';
        if ($errors) {
            $query = DB::table('system_error_logs')->selectRaw('id AS event_id, category AS action_key,
                recorded_at AS event_time, area AS detail')
                ->where('recorded_at','>=',$from)->where('recorded_at','<',$until);
            if ($f['action'] !== '') $query->where('category',$f['action']);
        } else {
            $query = DB::query()->fromSub($this->activity($from,$until,$f['action']),'events')
                ->leftJoin('users as u','u.id','=','events.actor_id')
                ->select('events.*','u.name as actor');
            if ($f['action'] !== '') $query->where('events.action_key',$f['action']);
            if ($f['q'] !== '') {
                $needle = '%'.strtr($f['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
                $query->where(function (Builder $q) use ($f,$needle) {
                    $q->whereRaw("u.name LIKE ? ESCAPE '!'",[$needle])
                      ->orWhereRaw("events.reference LIKE ? ESCAPE '!'",[$needle]);
                    if (preg_match('/^#?([1-9][0-9]{0,17})$/D',$f['q'],$m)) {
                        $q->orWhere('events.actor_id',$m[1])->orWhere('events.subject_id',$m[1]);
                    }
                });
            }
        }
        $rows = $query->orderByDesc('event_time')->orderByDesc('action_key')->orderByDesc('event_id')
            ->offset(($f['page']-1)*12)->limit(13)->get();
        $items = $rows->take(12)->map(function ($row) use ($errors) {
            $label = ($errors ? MonitoringLog::ERRORS : self::ACTIONS)[$row->action_key] ?? 'Other';
            $when = CarbonImmutable::parse($row->event_time,'UTC')->setTimezone('Asia/Colombo');
            $details = [];
            if ($errors) {
                $details[] = $row->detail;
            } else {
                if (in_array($row->action_key,['state','progress'],true)) $details[] = $row->detail;
                if ($row->reference) $details[] = $row->reference;
                if ($row->subject_id) $details[] = 'Account #'.$row->subject_id;
            }
            return [
                'date'=>$when->format('d M Y'), 'time'=>$when->format('H:i:s'), 'action'=>$label,
                'warning'=>$row->action_key === 'failed' || ($errors && $row->action_key !== 'demo'),
                'user'=>$errors ? null : ($row->actor ?? ($row->actor_id ? 'Account' : 'Unauthenticated')),
                'id'=>$errors ? null : $row->actor_id, 'detail'=>implode(' · ',$details),
                'entry'=>($errors ? 'E' : strtoupper($row->action_key)).'-'.$row->event_id,
            ];
        })->values();
        return ['items'=>$items,'more'=>$rows->count()>12];
    }

    public function health(): array
    {
        $now = CarbonImmutable::now('UTC');
        $minute = intdiv($now->timestamp,60);
        $tz = 'Asia/Colombo';
        $start = $now->setTimezone($tz)->startOfDay()->utc()->toDateTimeString();
        $samples = DB::table('system_health_checks')
            ->whereBetween('sample_minute',[$minute-59,$minute])->orderBy('sample_minute')->get()->keyBy('sample_minute');
        $latest = $samples->last() ?: DB::table('system_health_checks')
            ->where('sample_minute','<=',$minute)->orderByDesc('sample_minute')->first();
        $stale = !$latest || $minute - $latest->sample_minute >= 3;
        $bars = [];
        $good = 0;
        for ($n=$minute-59; $n<=$minute; $n++) {
            $sample = $samples->get($n);
            $state = !$sample ? 'No sample' : (!$sample->db_ok ? 'Database failed' : match($sample->web_state) {
                'online'=>'Passed', 'unexpected'=>'Unexpected response', 'unconfigured'=>'Check APP_URL', default=>'Unreachable',
            });
            if ($state === 'Passed') $good++;
            $bars[] = ['at'=>$now->subMinutes($minute-$n)->setTimezone($tz)->format('H:i'), 'state'=>$state];
        }
        $lastTime = $latest ? CarbonImmutable::parse($latest->recorded_at,'UTC')->setTimezone($tz)->format('d M Y, H:i:s') : null;
        $state = !$latest ? 'Waiting' : ($stale ? 'Stale' : match ($latest->web_state) {
            'online'=>'Online','unconfigured'=>'Check URL','unexpected'=>'Unexpected',default=>'Unreachable',
        });
        return compact('bars','good','lastTime','state','stale') + [
            'count'=>$samples->count(), 'http'=>$latest?->http_ms,
            'db'=>$latest?->db_ms, 'dbOK'=>(bool)$latest?->db_ok,
            'errors'=>DB::table('system_error_logs')->where('recorded_at','>=',$start)->where('category','<>','demo')->count(),
            'failed'=>DB::table('audit_logs')->where('recorded_at','>=',$start)->where('action','failed')->count(),
            'clock'=>$now->setTimezone($tz)->format('H:i:s'),
        ];
    }
}
