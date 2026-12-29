<?php

namespace App\Http\Controllers;

use App\Services\ResponseProgress;
use App\Services\TeamDispatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ResponseProgressController extends Controller
{
    public function __construct(private TeamDispatch $dispatch, private ResponseProgress $progress) {}

    public function advance(Request $request, string $assignment)
    {
        $id = $this->dispatch->actor($request,'responder');
        $input = $request->validate(['progress'=>['required','string',Rule::in(ResponseProgress::STEPS)]]);
        $incident = $this->progress->currentJobs($id)->where('job.id',$assignment)->value('i.id');
        abort_unless($incident,404);
        try {
            DB::transaction(function () use ($request,$incident,$assignment,$input) {
                ResponseProgress::touch($incident);
                $id = $this->dispatch->actor($request,'responder',true);
                $job = $this->progress->currentJobs($id)->where('job.id',$assignment)
                    ->where('i.id',$incident)->sharedLock()->first(['job.id']);
                abort_unless($job,404);
                $last = (int) DB::table('assignment_events')->where('assignment_id',$job->id)
                    ->orderByDesc('sequence_no')->value('sequence_no');
                abort_unless(ResponseProgress::next($last) === $input['progress'],409,
                    'A team member already updated this assignment. Check the latest step.');
                \App\Services\LiveUpdates::after('progress', (int)$job->id);
                DB::table('assignment_events')->insert([
                    'assignment_id'=>$job->id,'responder_id'=>$id,'sequence_no'=>$last+1,
                    'progress'=>$input['progress'],'recorded_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
                \App\Services\ResponseTracking::clear((int)$job->id,$input['progress'] === 'Work complete');
            },3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409,'The team has already recorded this step.');
        }

        return response()->json(['recorded'=>$input['progress']],201,['Cache-Control'=>'private, no-store']);
    }

    public function situation(Request $request, string $verification)
    {
        $id = $this->dispatch->actor($request,'officer');
        $input = $request->validate([
            'status'=>['required','string','max:40'],
            'version'=>['required','integer','min:0'],
            'sequence'=>['required','integer','min:1'],
        ]);
        $incident = $this->dispatch->referrals($id)->where('v.id',$verification)->value('i.id');
        abort_unless($incident,404);

        try {
            DB::transaction(function () use ($request,$verification,$incident,$input) {
                ResponseProgress::touch($incident,(int)$input['version']);
                $id = $this->dispatch->actor($request,'officer',true);
                $v = $this->dispatch->referrals($id)->where('v.id',$verification)
                    ->where('v.incident_id',$incident)->where('v.decision','Verified')
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as newer')
                        ->whereColumn('newer.incident_id','v.incident_id')->whereColumn('newer.revision','>','v.revision'))
                    ->sharedLock()->first(['v.id']);
                abort_unless($v,404);
                $last = DB::table('status_events')->where('incident_id',$incident)
                    ->orderByDesc('sequence_no')->sharedLock()->first(['sequence_no','status']);
                abort_unless($last && (int)$last->sequence_no === (int)$input['sequence'],409,
                    'The incident changed. Review the latest status.');
                // A release at one authority must not allow closure while another team is active.
                $active = $this->progress->ongoing()->where('v.incident_id',$incident)->exists();
                abort_unless(in_array($input['status'],ResponseProgress::options($last->status,$active),true),
                    409,'This status is unavailable. Review active teams and the latest incident status.');
                \App\Services\LiveUpdates::after('status', (int)$verification);
                DB::table('status_events')->insert([
                    'incident_id'=>$incident,'actor_id'=>$id,'sequence_no'=>$last->sequence_no+1,
                    'status'=>$input['status'],'recorded_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            },3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409,'The incident was updated elsewhere.');
        }

        return response()->json(['recorded'=>$input['status']],201,['Cache-Control'=>'private, no-store']);
    }
}