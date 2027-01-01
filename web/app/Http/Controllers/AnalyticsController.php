<?php

namespace App\Http\Controllers;

use App\Services\IncidentAnalytics;
use App\Services\TeamDispatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AnalyticsController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];

    public function __construct(private TeamDispatch $dispatch, private IncidentAnalytics $analytics) {}

    private function report(Request $request): array
    {
        $role = $request->user()->role?->code;
        abort_unless(in_array($role,['admin','officer'],true),403);
        $viewer = (string)$this->dispatch->actor($request,$role);
        $asOf = CarbonImmutable::now(IncidentAnalytics::ZONE);
        $options = [];
        foreach (['district'=>'districts','category'=>'disaster_categories'] as $field=>$table) {
            // Historical data must remain filterable if a lookup is retired.
            $options[$field] = DB::table($table)->orderBy('name')->pluck('name','id')->all();
        }
        $options['severity'] = array_combine(IncidentAnalytics::LEVELS,IncidentAnalytics::LEVELS);
        $input = $request->query() + [
            'from'=>$asOf->startOfMonth()->subMonths(5)->toDateString(),
            'to'=>$asOf->toDateString(),
        ];
        $rules = [
            'from'=>['bail','required','string','date_format:Y-m-d','after_or_equal:2000-01-01','before:2101-01-01'],
            'to'=>['bail','required','string','date_format:Y-m-d','after_or_equal:from','before:2101-01-01'],
        ];
        foreach ($options as $key=>$items) {
            $rules[$key]=['bail','nullable','string',Rule::in(array_keys($items))];
        }
        $v = validator($input,$rules);
        abort_if($v->fails(),422,'Check the date range, district, disaster type and severity.');
        $filters = array_filter($v->validated(),fn($value)=>$value!==null && $value!=='');
        $from = CarbonImmutable::parse($filters['from'],IncidentAnalytics::ZONE);
        $to = CarbonImmutable::parse($filters['to'],IncidentAnalytics::ZONE);
        abort_if($to->greaterThan($from->addDays(365)),422,'Choose up to 366 days.');
        $scope = [
            'District'=>$options['district'][$filters['district']??'']??'All districts',
            'Disaster type'=>$options['category'][$filters['category']??'']??'All types',
            'Severity'=>$filters['severity']??'All levels',
        ];
        $report = $this->analytics->build($filters,$asOf);
        $stamp = $asOf->format('d M Y, H:i:s');
        $today=$asOf->toDateString();
        return compact('today','viewer','role','filters','options','scope','stamp','report');
    }

    public function index(Request $request)
    {
        return response()->view('analytics.index',$this->report($request),200,self::HEADERS);
    }

    public function updates(Request $request)
    {
        $data = $this->report($request);
        return response()->json([
            'today'=>$data['today'],'viewer'=>$data['viewer'],'role'=>$data['role'],'stamp'=>$data['stamp'],
            'html'=>view('analytics.summary',$data)->render(),
        ],200,self::HEADERS);
    }

    public function export(Request $request)
    {
        $data = $this->report($request);
        $filters = $data['filters'];
        $r = $data['report'];
        $rows = [
            ['DMEAS incident report','Sri Lanka time'],['Generated',$data['stamp']],
            ['Reported from',$filters['from']],['Reported through',$filters['to']],
        ];
        foreach ($data['scope'] as $name=>$value) $rows[]=[$name,$value];
        $rows[] = [];
        $rows[] = ['Group','Label','Reports','Verified','Pending','Rejected','Open verified',
            'Closed','Confirmed zones','Local alert records','Team assignments'];
        foreach (['Summary'=>['All'=>$r['totals']],$r['daily']?'Day':'Month'=>$r['series'],
                 'District'=>$r['districts'],'Type'=>$r['categories'],'Severity'=>$r['levels']] as $key=>$groups) {
            foreach ($groups as $label=>$group) $rows[]=[$key,$label,...array_values($group)];
        }
        $rows[]=[];
        $rows[]=['Elapsed from report','Mean minutes','Incidents with event'];
        foreach (['dispatch'=>'First team assignment','ack'=>'First responder acknowledgement','closure'=>'Closure'] as $metric=>$label) {
            $sample=$r['times'][$metric];
            $rows[]=[$label,$sample['minutes']??'N/A',$sample['count']];
        }
        $rows[]=['Distinct teams',$r['teams']];
        $rows[]=['Unreleased assignments',$r['active']];
        $rows[]=['Total team minutes including active jobs',$r['occupied']];
        $rows[]=[];
        $rows[]=['Review and response','Reports'];
        foreach (['waiting_day'=>'Pending for at least 24 hours','priority_open'=>'High or critical open incidents',
            'with_team'=>'Open with a team assigned','released_only'=>'Open with only released assignments',
            'never_assigned'=>'Open with no assignment history'] as $key=>$label) {
            $rows[]=[$label,$r['work'][$key]];
        }
        $rows[]=['Open incident stage','Incidents'];
        foreach ($r['stages'] as $stage=>$count) $rows[]=[$stage,$count];
        $rows[]=['Measure','Percent','Denominator'];
        foreach (['Verified share'=>[$r['totals']['verified'],$r['totals']['reports'],'All reports'],
            'Closure rate'=>[$r['totals']['closed'],$r['totals']['verified'],'Verified incidents'],
            'Active team coverage'=>[$r['work']['with_team'],$r['totals']['open'],'Open verified incidents']] as $measure=>[$n,$base,$description]) {
            $rows[]=[$measure, $base ? round(100*$n/$base,1) : 'N/A', $description];
        }
        $rows[]=['Scope','Latest outcomes for the selected report dates. Missing times excluded.'];
        $rows[]=['Local alert records','In-app deliveries, not views or unique people.'];
        $rows[]=['Severity','Confirmed where available, otherwise reported.'];
        $file='DMEAS-'.$filters['from'].'-'.$filters['to'].'.csv';
        return response()->streamDownload(static function () use ($rows) {
            $out=fopen('php://output','wb');
            fwrite($out,"\xEF\xBB\xBF");
            foreach ($rows as $row) {
                // Treat spreadsheet formula prefixes in lookup names as text.
                $safe=array_map(static function ($value) {
                    if (!is_string($value)) return $value;
                    $value=str_replace(["\r","\n","\t"],' ',$value);
                    return preg_match('/^[\p{Z}\p{C}\s]*[=+\-@＝＋－＠]/u',$value) ? "'".$value : $value;
                },$row);
                fputcsv($out,$safe,',','"','',"\r\n");
            }
            fclose($out);
        },$file,self::HEADERS+['Content-Type'=>'text/csv; charset=UTF-8']);
    }
}
