<?php

namespace App\Http\Controllers;

use App\Services\IncidentCommunication;
use App\Services\TeamDispatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CommunicationController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store'];
    private const PAGE=30;

    public function __construct(private IncidentCommunication $comms, private TeamDispatch $dispatch) {}

    private function actor(Request $request): array
    {
        $role=$request->user()->role?->code;
        abort_unless(in_array($role,['officer','responder','civilian'],true),403);
        return [$this->dispatch->actor($request,$role),$role];
    }

    public function index(Request $request)
    {
        [$id,$role]=$this->actor($request);
        return response()->view('communication.index',compact('id','role'),200,self::HEADERS);
    }

    public function unread(Request $request)
    {
        [$id,$role]=$this->actor($request);
        $unread=$this->comms->visible($id,$role)->whereNull('x.read_at')->count();
        return response()->json(['viewer'=>(string)$id,'role'=>$role,'unread'=>$unread],200,self::HEADERS);
    }

    public function updates(Request $request)
    {
        [$id,$role]=$this->actor($request);
        $input=$request->validate([
            'tab'=>['sometimes','in:chat,news'],
            'room'=>['sometimes','integer','min:1','max:999999999999999999'],
            'before'=>['sometimes','integer','min:1','max:999999999999999999'],
        ]);
        $tab=$input['tab'] ?? ($role==='civilian' ? 'news':'chat');
        abort_if($role==='civilian' && $tab==='chat',403);
        $rooms=$this->comms->rooms($id,$role);
        $choices=$role==='officer' ? $this->comms->choices($id,$rooms) : [];
        $source=$this->comms->visible($id,$role);
        $stats=(clone $source)->whereNull('x.read_at')
            ->selectRaw("CASE WHEN p.channel='chat' THEN p.assignment_id ELSE 0 END as room_id, COUNT(*) as amount")
            ->groupBy('room_id')->get()->pluck('amount','room_id');
        foreach ($rooms as &$r) $r['unread']=(int)$stats->get($r['id'],0);
        unset($r);
        $room=null;
        if ($tab==='chat') {
            $room=isset($input['room'])?(string)$input['room']:($rooms[0]['id']??null);
            if ($room!==null) abort_unless(in_array($room,array_column($rooms,'id'),true),404);
            $source->where('p.channel','chat')->where('p.assignment_id',$room);
        } else {
            $source->where('p.channel','<>','chat');
        }
        $rows=$source->join('users as writer','writer.id','=','p.author_id')
            ->join('verifications as decn','decn.id','=','p.verification_id')
            ->join('incidents as inc','inc.id','=','decn.incident_id')
            ->join('districts as dist','dist.id','=','inc.district_id')
            ->join('disaster_categories as cat','cat.id','=','inc.category_id')
            ->leftJoin('assignments as job','job.id','=','p.assignment_id')
            ->leftJoin('response_teams as team','team.id','=','job.team_id')
            ->leftJoin('referrals as ref','ref.id','=','p.referral_id')
            ->leftJoin('authorities as office','office.id','=','ref.authority_id')
            ->when(isset($input['before']),fn($q)=>$q->where('p.id','<',$input['before']))
            ->orderByDesc('p.id')->limit(self::PAGE+1)
            ->get(['p.id','p.body','p.channel','p.author_id','p.author_role','p.sent_at',
                'x.read_at','writer.name as writer','inc.reference','cat.name as category',
                'dist.name as district','team.name as team','office.name as office']);
        $posts=$rows->take(self::PAGE)->map(static fn($p)=>[
            'id'=>(string)$p->id,'body'=>$p->body,'mine'=>(int)$p->author_id===$id,
            'by'=>$role==='civilian'?'Government Officer':$p->writer,
            'role'=>$p->author_role==='officer'?'Government Officer':'Emergency Responder',
            'unread'=>$p->read_at===null,'reference'=>$p->reference,
            'audience'=>match($p->channel){
                'team'=>'Team · '.$p->team,'office'=>'Authority · '.$p->office,
                'civilian'=>'Local alert · '.$p->category.' in '.$p->district,default=>'Assignment chat',
            },
            'time'=>CarbonImmutable::parse($p->sent_at,'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i:s'),
        ])->values();
        return response()->json([
            'viewer'=>(string)$id,'role'=>$role,'tab'=>$tab,'room'=>$room,'rooms'=>$rooms,
            'choices'=>$choices,'posts'=>$posts,'older'=>$rows->count()>self::PAGE,
            'unread'=>(int)$stats->sum(),'announcements'=>(int)$stats->get(0,0),
        ],200,self::HEADERS);
    }

    public function send(Request $request)
    {
        [$id,$role]=$this->actor($request);
        abort_if($role==='civilian',403);
        $input=$request->validate([
            'target'=>['required','string','regex:/^(chat|team|office|civilian):[1-9][0-9]{0,17}$/D'],
            'body'=>['required','string','max:1000','regex:/[^\p{Z}\p{C}\s]/u'],
            'request_key'=>['required','uuid'],
        ]);
        if (!str_starts_with($input['target'],'chat:')) {
            abort_unless($role==='officer',403);
            $request->validate(['confirm'=>['accepted']]);
        }
        $created=$this->comms->send($id,$role,$input);
        return response()->json(compact('created'),$created?201:200,self::HEADERS);
    }

    public function read(Request $request)
    {
        [$id,$role]=$this->actor($request);
        $input=$request->validate([
            'ids'=>['required','array','min:1','max:30'],
            'ids.*'=>['required','integer','min:1','max:999999999999999999','distinct'],
        ]);
        $ids=$input['ids'];
        DB::transaction(function () use ($id,$role,$ids) {
            $allowed=$this->comms->visible($id,$role)->whereIn('p.id',$ids)->sharedLock()->pluck('p.id');
            abort_unless($allowed->count()===count($ids),404);
            DB::table('communication_receipts')->where('user_id',$id)->whereIn('post_id',$allowed)
                ->whereNull('read_at')->update(['read_at'=>now('UTC')->format('Y-m-d H:i:s.u')]);
        },3);
        \App\Services\LiveUpdates::after('messageRead', (int)$id);
        return response()->json(['read'=>true],200,self::HEADERS);
    }
}
