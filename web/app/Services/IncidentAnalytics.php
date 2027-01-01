<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class IncidentAnalytics
{
    public const ZONE = 'Asia/Colombo';
    public const LEVELS = ['Low','Medium','High','Critical'];
    private const EMPTY = ['reports'=>0,'verified'=>0,'pending'=>0,'rejected'=>0,'open'=>0,'closed'=>0,
        'zones'=>0,'alerts'=>0,'assignments'=>0];

    // Cohort dates are the report dates. Later outcomes still belong to the original report.
    // The latest decision and latest public status are selected independently.
    private function rows(array $filters, CarbonImmutable $start, CarbonImmutable $end)
    {
        $query = DB::table('incidents as i')
            ->join('districts as d','d.id','=','i.district_id')
            ->join('disaster_categories as c','c.id','=','i.category_id')
            ->leftJoin('verifications as v','v.incident_id','=','i.id')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('verifications as vv')
                ->whereColumn('vv.incident_id','i.id')->whereColumn('vv.revision','>','v.revision'))
            ->leftJoin('status_events as s','s.incident_id','=','i.id')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('status_events as ss')
                ->whereColumn('ss.incident_id','i.id')->whereColumn('ss.sequence_no','>','s.sequence_no'))
            ->leftJoin('verified_zones as z','z.verification_id','=','v.id')
            ->leftJoin('referrals as r','r.verification_id','=','v.id')
            ->leftJoin('assignments as j','j.referral_id','=','r.id')
            ->leftJoin('assignment_releases as stop','stop.assignment_id','=','j.id')
            ->leftJoin('assignment_events as ack',fn($join)=>$join->on('ack.assignment_id','=','j.id')
                ->where('ack.progress','Acknowledged'))
            ->where('i.reported_at','>=',$start->utc()->toDateTimeString())
            ->where('i.reported_at','<',$end->utc()->toDateTimeString())
            ->select(['i.id','i.reported_at','d.name as district','c.name as category',
                'v.decision','s.status','s.recorded_at as status_time','z.verification_id as zone',
                'j.id as job','j.team_id','j.assigned_at','stop.released_at','ack.recorded_at as accepted'])
            ->selectSub(fn($q)=>$q->from('local_alerts as l')->selectRaw('COUNT(*)')
                ->whereColumn('l.verification_id','v.id'),'alerts')
            ->selectRaw('COALESCE(v.confirmed_severity,i.severity) as level_name');
        foreach (['district','category'] as $field) {
            if (isset($filters[$field])) $query->where('i.'.$field.'_id',$filters[$field]);
        }
        if (isset($filters['severity'])) {
            $query->whereRaw('COALESCE(v.confirmed_severity,i.severity) = ?',[$filters['severity']]);
        }
        return $query->orderBy('i.id')->orderBy('j.id')->cursor();
    }

    // Referrals without assignments, and repeated assignments, must not multiply incident counts.
    private function incidents(iterable $rows): \Generator
    {
        $item = null;
        foreach ($rows as $row) {
            if ($item === null || $item->id !== $row->id) {
                if ($item !== null) yield $item;
                $item = $row;
                $item->jobs = [];
            }
            if ($row->job !== null && $item->decision === 'Verified') {
                $item->jobs[$row->job] = [$row->team_id, $row->assigned_at, $row->accepted, $row->released_at];
            }
        }
        if ($item !== null) yield $item;
    }

    private static function seconds(string $time): float
    {
        return (float) (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->format('U.u');
    }

    private static function tally(array &$group, object $row, string $bucket): void
    {
        $group['reports']++;
        $group[$bucket]++;
        if ($bucket === 'verified') {
            $group[$row->status==='Closed' ? 'closed':'open']++;
            $group['alerts'] += (int)$row->alerts;
            $group['zones'] += (int)($row->zone !== null);
            $group['assignments'] += count($row->jobs);
        }
    }

    public function build(array $filters, CarbonImmutable $asOf): array
    {
        $start = CarbonImmutable::parse($filters['from'], self::ZONE)->startOfDay();
        $end = CarbonImmutable::parse($filters['to'], self::ZONE)->startOfDay()->addDay();
        $daily = $start->diffInDays($end) <= 31;
        $format = $daily ? 'Y-m-d':'Y-m';
        $series = $districts = $categories = $teams = [];
        $levels = array_fill_keys(self::LEVELS,self::EMPTY);
        for ($date=$daily ? $start : $start->startOfMonth(); $date<$end;
             $date=$daily ? $date->addDay() : $date->addMonth()) {
            $series[$date->format($format)] = self::EMPTY;
        }
        $totals = self::EMPTY;
        $active = $occupied = 0;
        // Count each report once, even when separate authorities assigned several teams.
        $work = ['waiting_day'=>0, 'priority_open'=>0, 'with_team'=>0,
            'released_only'=>0, 'never_assigned'=>0];
        $stages = array_fill_keys(['Verified', 'Under Investigation', 'Emergency Response Dispatched',
            'Area Evacuated', 'Situation Under Control'], 0);
        $times = array_fill_keys(['dispatch','ack','closure'],['seconds'=>0,'n'=>0]);
        $now = (float)$asOf->format('U.u');
        foreach ($this->incidents($this->rows($filters,$start,$end)) as $row) {
            $period = CarbonImmutable::parse($row->reported_at,'UTC')->setTimezone(self::ZONE)->format($format);
            $districts[$row->district] ??= self::EMPTY;
            $categories[$row->category] ??= self::EMPTY;
            $levels[$row->level_name] ??= self::EMPTY;
            $bucket = match($row->decision) {
                'Verified'=>'verified', 'Rejected'=>'rejected', default=>'pending',
            };
            self::tally($totals,$row,$bucket);
            self::tally($districts[$row->district],$row,$bucket);
            self::tally($categories[$row->category],$row,$bucket);
            self::tally($levels[$row->level_name],$row,$bucket);
            self::tally($series[$period],$row,$bucket);
            if ($bucket === 'pending' && $now - self::seconds($row->reported_at) >= 86400) {
                $work['waiting_day']++;
            }
            if ($bucket !== 'verified') continue;
            if ($row->status !== 'Closed') {
                $stage = $row->status ?? '';
                if (!array_key_exists($stage, $stages)) $stage = 'Other';
                $stages[$stage] = ($stages[$stage] ?? 0) + 1;
                if (in_array($row->level_name, ['High', 'Critical'], true)) $work['priority_open']++;
                if (!$row->jobs) $work['never_assigned']++;
                elseif (in_array(null, array_column($row->jobs, 3), true)) $work['with_team']++;
                else $work['released_only']++;
            }

            $reported = self::seconds($row->reported_at);
            $first = $ack = null;
            foreach ($row->jobs as [$team,$sent,$accepted,$released]) {
                $teams[$team] = true;
                $at = self::seconds($sent);
                $until = $released === null ? $now : self::seconds($released);
                if ($released === null) $active++;
                if ($until >= $at) $occupied += $until - $at;
                if ($at < $reported) continue;
                if ($first === null || $at < $first) $first = $at;
                if ($accepted !== null) {
                    $when = self::seconds($accepted);
                    if ($when >= $at && $when <= $until && ($ack === null || $when < $ack)) $ack = $when;
                }
            }
            $closed = $row->status === 'Closed' ? self::seconds($row->status_time) : null;
            foreach (['dispatch'=>$first,'ack'=>$ack,'closure'=>$closed] as $metric=>$when) {
                if ($when !== null && $when >= $reported) {
                    $times[$metric]['seconds'] += $when - $reported;
                    $times[$metric]['n']++;
                }
            }
        }
        foreach ($times as $key=>$data) {
            $times[$key] = ['count'=>$data['n'],
                'minutes'=>$data['n'] ? round($data['seconds']/(60*$data['n']),1) : null];
        }
        $rank = static function (array $groups): array {
            ksort($groups,SORT_NATURAL | SORT_FLAG_CASE);
            uasort($groups,fn($a,$b)=>$b['verified']<=>$a['verified'] ?: $b['reports']<=>$a['reports']);
            return $groups;
        };
        return [
            'work'=>$work, 'stages'=>$stages,
            'totals'=>$totals,'daily'=>$daily,'series'=>$series,
            'districts'=>$rank($districts),'categories'=>$rank($categories),'levels'=>$levels,
            'times'=>$times,'teams'=>count($teams),'active'=>$active,'occupied'=>round($occupied/60,1),
        ];
    }
}
