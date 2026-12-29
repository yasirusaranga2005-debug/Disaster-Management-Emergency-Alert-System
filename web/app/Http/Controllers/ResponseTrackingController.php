<?php

namespace App\Http\Controllers;

use App\Services\ResponseTracking;
use App\Services\TeamDispatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ResponseTrackingController extends Controller
{
    private const HEADERS = [
        'Cache-Control'=>'private, no-store','Referrer-Policy'=>'strict-origin-when-cross-origin',
        'Permissions-Policy'=>'geolocation=(self)',
    ];

    public function __construct(private ResponseTracking $tracking, private TeamDispatch $dispatch) {}

    private function role(Request $request): string
    {
        $role = $request->user()->role?->code;
        abort_unless(in_array($role,['responder','officer'],true),403);
        $this->dispatch->actor($request,$role);
        return $role;
    }

    public function index(Request $request)
    {
        $role = $this->role($request);
        return response()->view('teams.tracking',[
            'role'=>$role, 'viewer'=>$request->user()->getKey(),
            'labels'=>ResponseTracking::LABELS,'demo'=>app()->environment('local','testing'),
        ],200,self::HEADERS);
    }

    public function updates(Request $request)
    {
        return response()->json($this->tracking->snapshot($request,$this->role($request)),200,self::HEADERS);
    }

    private function save(Request $request, string $assignment, string $action, array $rules)
    {
        $this->dispatch->actor($request,$action === 'publication' ? 'officer' : 'responder');
        // Never flash coordinate fields into a redirect or accept them in a URL.
        abort_unless($request->isJson() && $request->expectsJson() && !$request->query->count(),415);
        $check = Validator::make($request->json()->all(),$rules);
        if ($check->fails()) return response()->json(['error'=>'Check your selection and consent.'],422,self::HEADERS);
        $this->tracking->change($request,$assignment,$action,$check->validated());
        return response()->json(['saved'=>true],200,self::HEADERS);
    }

    public function point(Request $request,string $assignment)
    {
        return $this->save($request,$assignment,'point',[
            'version'=>['required','integer','min:0'],
            'consent'=>['required','accepted'],
            'source'=>['required','string','in:device,demo'],
            'intent'=>['required','string','in:start,refresh'],
            'sample'=>['required_if:source,demo','integer','between:0,2'],
            'latitude'=>['required_if:source,device','numeric','between:-85,85'],
            'longitude'=>['required_if:source,device','numeric','between:-180,180'],
            'accuracy'=>['required_if:source,device','numeric','between:0,100000'],
        ]);
    }

    public function stop(Request $request,string $assignment)
    {
        return $this->save($request,$assignment,'stop',['version'=>['required','integer','min:0']]);
    }

    public function publication(Request $request,string $assignment)
    {
        return $this->save($request,$assignment,'publication',[
            'revision'=>['required','integer','min:0'],
            'step'=>['required','integer','between:0,4'],
            'action'=>['required','string','in:publish,withdraw'],
            'service'=>['required_if:action,publish','string',Rule::in(ResponseTracking::LABELS)],
            'confirm'=>['required','accepted'],
        ]);
    }
}
