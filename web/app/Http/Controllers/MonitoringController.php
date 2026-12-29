<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{MonitoringLog,MonitoringTimeline};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MonitoringController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];

    public function pulse()
    {
        return response()->noContent(204, ['X-DMEAS-Pulse'=>'1','Cache-Control'=>'no-store']);
    }

    private function data(Request $request, MonitoringTimeline $timeline): array
    {
        $viewer = $request->user()->getKey();
        abort_unless(User::whereKey($viewer)->where('active',true)->whereNotNull('email_verified_at')
            ->whereHas('role',fn($q)=>$q->where('code','admin'))->exists(),403);

        $today = CarbonImmutable::now('Asia/Colombo')->startOfDay();
        $f = $request->query() + [
            'from'=>$today->subDays(6)->toDateString(), 'to'=>$today->toDateString(),
            'tab'=>'activity','page'=>1,'q'=>'','action'=>'',
        ];
        $labels = $f['tab'] === 'errors' ? MonitoringLog::ERRORS : MonitoringTimeline::ACTIONS;
        $v = validator($f,[
            'from'=>['required','string','date_format:Y-m-d','after_or_equal:2000-01-01','before_or_equal:2100-12-31'],
            'to'=>['required','string','date_format:Y-m-d','after_or_equal:from','before_or_equal:2100-12-31'],
            'tab'=>['required','string',Rule::in(['activity','errors'])],
            'page'=>['required','integer','min:1','max:100000'],
            'action'=>['nullable','string',Rule::in(array_keys($labels))],
            'q'=>['nullable','string','max:100'],
        ]);
        abort_if($v->fails(),422,'Check your monitoring filters.');
        $f = $v->validated();
        abort_if(CarbonImmutable::parse($f['from'],'UTC')->addDays(30)->toDateString() < $f['to'],
            422, 'Choose up to 31 days.');
        $f['page'] = (int)$f['page'];
        $f['q'] = $f['tab'] === 'errors' ? '' : trim($f['q'] ?? '');
        $f['action'] ??= '';
        $health = $timeline->health();
        $page = $timeline->page($f);
        return compact('viewer','f','labels','health','page');
    }

    public function index(Request $request, MonitoringTimeline $timeline)
    {
        return response()->view('monitoring.index',$this->data($request,$timeline),200,self::PRIVATE_HEADERS);
    }

    public function updates(Request $request, MonitoringTimeline $timeline)
    {
        $data = $this->data($request,$timeline);
        return response()->json([
            'viewer'=>(string)$data['viewer'], 'clock'=>$data['health']['clock'],
            'health'=>view('monitoring.health',$data)->render(),
            'results'=>view('monitoring.results',$data)->render(),
        ],200,self::PRIVATE_HEADERS);
    }
}
