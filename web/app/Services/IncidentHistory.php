<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IncidentHistory
{
    public const FIELDS = ['title'=>'Title','landmark'=>'Landmark','description'=>'Description'];
    public const LIMITS = ['title'=>150,'landmark'=>255,'description'=>10000];
    public const FILTERS = ['all'=>'All','open'=>'Open','closed'=>'Closed','rejected'=>'Rejected','corrected'=>'Corrected'];

    public static function local(?string $value): string
    {
        return $value === null ? 'Not supplied' : CarbonImmutable::parse($value,'UTC')
            ->setTimezone('Asia/Colombo')->format('d M Y, H:i:s');
    }

    // The latest deciding officer retains access when the reporter or a lookup is deactivated.
    private function scope(int $actor): Builder
    {
        return DB::table('incidents as i')
            ->join('verifications as v','v.incident_id','=','i.id')
            ->join('users as reviewer','reviewer.id','=','v.officer_id')
            ->join('roles as role','role.id','=','reviewer.role_id')
            ->join('districts as d','d.id','=','i.district_id')
            ->join('disaster_categories as cat','cat.id','=','i.category_id')
            ->join('status_events as s','s.incident_id','=','i.id')
            ->where('reviewer.id',$actor)->where('reviewer.active',true)
            ->whereNotNull('reviewer.email_verified_at')->where('role.code','officer')
            ->where('i.reporter_id','<>',$actor)->whereIn('v.decision',['Verified','Rejected'])
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('verifications as newer')
                ->whereColumn('newer.incident_id','i.id')->whereColumn('newer.revision','>','v.revision'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('status_events as next_status')
                ->whereColumn('next_status.incident_id','i.id')->whereColumn('next_status.sequence_no','>','s.sequence_no'));
    }

    public function search(int $actor, array $filters): array
    {
        $source = $this->scope($actor)->select(['i.id','i.reference','i.title','i.reported_at',
            'cat.name as category','d.name as district','s.status','v.decision'])
            ->selectSub(DB::table('incident_corrections as ct')->select('ct.corrected_value')
                ->whereColumn('ct.incident_id','i.id')->where('ct.field_key','title')
                ->orderByDesc('ct.sequence_no')->limit(1),'latest_title')
            ->selectSub(DB::table('incident_corrections as n')->selectRaw('COUNT(*)')
                ->whereColumn('n.incident_id','i.id'),'editions');
        $query = DB::query()->fromSub($source,'records');
        if ($filters['q'] !== '') {
            $pattern = '%'.strtr($filters['q'],['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $query->where(function ($q) use ($pattern) {
                foreach (['title','latest_title','reference','district','category'] as $key) {
                    $q->orWhereRaw("records.$key LIKE ? ESCAPE '!'",[$pattern]);
                }
            });
        }
        $counts = array_fill_keys(array_keys(self::FILTERS),0);
        $grouped = (clone $query)->selectRaw("CASE WHEN decision='Rejected' THEN 'rejected'
            WHEN status='Closed' THEN 'closed' ELSE 'open' END AS bucket, COUNT(*) AS amount,
            SUM(CASE WHEN editions > 0 THEN 1 ELSE 0 END) AS corrected_count")->groupBy('bucket')->get();
        foreach ($grouped as $row) {
            $counts[$row->bucket] = (int)$row->amount;
            $counts['all'] += (int)$row->amount;
            $counts['corrected'] += (int)$row->corrected_count;
        }
        $box = $filters['box'];
        match ($box) {
            'rejected'=>$query->where('decision','Rejected'),
            'closed'=>$query->where('decision','Verified')->where('status','Closed'),
            'open'=>$query->where('decision','Verified')->where('status','<>','Closed'),
            'corrected'=>$query->where('editions','>',0),
            default=>null,
        };
        $last = max(1,(int)ceil($counts[$box]/8));
        $page = min($filters['page'],$last);
        $records = $query->orderByDesc('reported_at')->orderByDesc('id')->forPage($page,8)->get();
        return compact('records','counts','last','page');
    }

    // An unchanged live check only needs the viewer scope and the three version numbers.
    public function stamp(int $actor, string $reference): string
    {
        $row = $this->scope($actor)->where('i.reference',$reference)
            ->select(['v.revision','s.sequence_no'])
            ->selectSub(DB::table('incident_corrections as c')->selectRaw('MAX(c.sequence_no)')
                ->whereColumn('c.incident_id','i.id'),'latest')->first();
        abort_unless($row,404);
        return implode('-',[$row->revision,$row->sequence_no,(int)$row->latest]);
    }

    public function detail(int $actor, string $reference, int $requested): array
    {
        return DB::transaction(function () use ($actor,$reference,$requested) {
            $report = $this->scope($actor)->where('i.reference',$reference)->first([
                'i.id','i.reference','i.title','i.description','i.landmark','i.reported_at','i.occurred_at',
                'i.latitude','i.longitude','i.severity','d.name as district','cat.name as category',
                'v.revision','v.decision','v.decided_at','v.confirmed_severity','v.radius_m','v.reason',
                's.status','s.sequence_no as status_version',
            ]);
            abort_unless($report,404);
            $base = DB::table('incident_corrections as c')->where('c.incident_id',$report->id);
            $version = (int)(clone $base)->max('c.sequence_no');
            $base->where('c.sequence_no','<=',$version);
            $current = [];
            foreach (self::FIELDS as $field=>$label) {
                $value = (clone $base)->where('c.field_key',$field)->orderByDesc('c.sequence_no')->value('c.corrected_value');
                $current[$field] = $value ?? $report->$field;
            }
            $last = max(1,(int)ceil($version/6));
            $page = min($last, $requested);
            $history = $base->join('users as author','author.id','=','c.officer_id')
                ->select(['c.field_key','c.corrected_value','c.reason','c.sequence_no','c.recorded_at',
                    'author.name as author','c.officer_id'])
                ->selectSub(DB::table('incident_corrections as prev')->select('prev.corrected_value')
                    ->whereColumn('prev.incident_id','c.incident_id')->whereColumn('prev.field_key','c.field_key')
                    ->whereColumn('prev.sequence_no','<','c.sequence_no')->orderByDesc('prev.sequence_no')->limit(1),'previous')
                ->orderByDesc('c.sequence_no')->forPage($page,6)->get();
            $states = DB::table('status_events')->where('incident_id',$report->id)
                ->where('sequence_no','<=',$report->status_version)->orderBy('sequence_no')->get(['status','recorded_at']);
            $files = DB::table('incident_media')->where('incident_id',$report->id)->orderBy('id')->get(['id','mime_type']);
            $stamp = implode('-',[$report->revision,$report->status_version,$version]);
            return compact('report','current','history','version','page','last','states','files','stamp');
        });
    }

    private function write(int $actor, string $reference, array $data, bool $retry): array
    {
        // No UPDATE locks or edits on the original. Unique keys serialize competing new versions.
        $record = $this->scope($actor)->where('i.reference',$reference)->sharedLock()
            ->first(['i.id','i.title','i.landmark','i.description','v.id as decision_id','v.revision']);
        abort_unless($record,404);
        abort_if((int)$record->revision !== $data['revision'],409,'The review changed. Reload the record.');
        $field = $data['field'];
        $request = DB::table('incident_corrections')->where('officer_id',$actor)
            ->where('request_key',$data['key'])->first();
        if ($request) {
            abort_unless((int)$request->incident_id === (int)$record->id &&
                (int)$request->verification_id === (int)$record->decision_id &&
                (int)$request->sequence_no === $data['version']+1 && $request->field_key === $field &&
                $request->corrected_value === $data['value'] && $request->reason === $data['reason'],
                409,'This request has already been used. Review the history.');
            return ['created'=>false,'version'=>(int)$request->sequence_no];
        }

        $entries = DB::table('incident_corrections')->where('incident_id',$record->id);
        $base = (int)(clone $entries)->max('sequence_no');
        abort_if($retry || $base !== $data['version'],409,'A correction was added. Review the latest version.');
        $previous = $entries->where('field_key',$field)->orderByDesc('sequence_no')->value('corrected_value')
            ?? $record->$field;
        if (self::clean((string)$previous) === $data['value']) {
            throw ValidationException::withMessages(['value'=>'Enter a value different from the current one.']);
        }

        DB::table('incident_corrections')->insert([
            'incident_id'=>$record->id, 'verification_id'=>$record->decision_id, 'officer_id'=>$actor,
            'sequence_no'=>$base+1, 'field_key'=>$field, 'corrected_value'=>$data['value'],
            'reason'=>$data['reason'], 'request_key'=>$data['key'],
            'recorded_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        return ['created'=>true,'version'=>$base+1];
    }

    public static function clean(string $text): string
    {
        return trim(str_replace(["\r\n","\r"],"\n",$text));
    }

    public function append(int $actor, string $reference, array $input): array
    {
        $input['value'] = self::clean($input['value']);
        $input['reason'] = self::clean($input['reason']);
        $input['key'] = strtolower($input['key']);
        try {
            return DB::transaction(fn()=>$this->write($actor,$reference,$input,false),3);
        } catch (UniqueConstraintViolationException) {
            // Re-authorize in a fresh transaction and acknowledge only an exact replay.
            return DB::transaction(fn()=>$this->write($actor,$reference,$input,true),3);
        }
    }
}
