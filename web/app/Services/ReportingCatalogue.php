<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReportingCatalogue
{
    public const TYPES = [
        'district'=>['districts','district_id','District',100],
        'category'=>['disaster_categories','category_id','Disaster type',80],
    ];

    public function admin(int $id, bool $lock = false): void
    {
        $reader = DB::table('users as u')->join('roles as r','r.id','=','u.role_id')
            ->where('u.id',$id)->where('u.active',true)->whereNotNull('u.email_verified_at')
            ->where('r.code','admin');
        if ($lock) $reader->sharedLock();
        abort_unless($reader->first(['u.id']),403);
    }

    public function rows(string $kind): array
    {
        [$table,$fk] = self::TYPES[$kind];
        return DB::table($table.' as t')->select(['t.id','t.name','t.active'])
            ->selectSub(DB::table('catalogue_changes as c')->selectRaw('MAX(c.revision)')
                ->whereColumn('c.'.$fk,'t.id'),'version')
            ->selectSub(DB::table('incidents as i')->selectRaw('COUNT(*)')
                ->whereColumn('i.'.$fk,'t.id'),'reports')
            ->orderBy('t.name')->orderBy('t.id')->get()->map(fn($r)=>[
                'id'=>(int)$r->id,'name'=>$r->name,'active'=>(bool)$r->active,
                'version'=>(int)$r->version,'reports'=>(int)$r->reports,
            ])->all();
    }

    private function constraints(string $kind, object $row): array
    {
        [$table,$fk] = self::TYPES[$kind];
        $id = $row->id;
        $linked = DB::table('incidents')->where($fk,$id);
        $total = (clone $linked)->count();
        // Missing status is treated as open. Only the latest event can release a dependency.
        $open = $linked->whereNotExists(fn($q)=>$q->selectRaw('1')->from('status_events as s')
            ->whereColumn('s.incident_id','incidents.id')->whereIn('s.status',['Closed','Rejected'])
            ->whereNotExists(fn($n)=>$n->selectRaw('1')->from('status_events as newer')
                ->whereColumn('newer.incident_id','s.incident_id')
                ->whereColumn('newer.sequence_no','>','s.sequence_no')))->count();

        $blocked = [];
        if ($open) $blocked[] = "Open reports ($open)";
        if ($kind==='district') {
            $offices = DB::table('authorities')->where('district_id',$id);
            $facilities = ResourceDirectory::latest()->where('r.district_id',$id)->where('r.active',true)->count();
            $used = $total || (clone $offices)->exists() || DB::table('resource_versions')->where('district_id',$id)->exists();
            $active = $offices->where('active',true)->count();
            if ($active) $blocked[] = "Active authorities ($active)";
            if ($facilities) $blocked[] = "Active resources ($facilities)";
        } else {
            $rules = DB::table('routing_rules')->where('category_id',$id);
            $used = $total || (clone $rules)->exists() || array_key_exists($row->name,config('affected_areas',[]));
            $active = $rules->where('active',true)->count();
            if ($active) $blocked[] = "Active routing rules ($active)";
        }
        if ($row->active && !DB::table($table)->where('active',true)->where('id','<>',$id)->exists()) {
            $blocked[] = 'Keep at least one active option';
        }
        $createdHere = DB::table('catalogue_changes')->where($fk,$id)->where('operation','Added')->exists();
        $rename = !$createdHere ? 'Original list names are protected.' :
            ($used ? 'A linked name must stay unchanged for historical records.' : '');
        return ['blocked'=>$blocked,'rename'=>$rename,'open'=>$open,'total'=>$total];
    }

    public function detail(string $kind, int $id, int $page): array
    {
        [$table,$fk] = self::TYPES[$kind];
        return DB::transaction(function () use ($kind,$id,$page,$table,$fk) {
            $item = DB::table($table)->where('id',$id)->first();
            abort_unless($item,404);
            $log = DB::table('catalogue_changes as h')->where('h.'.$fk,$id);
            $version = (int)(clone $log)->max('revision');
            $last = max(1,(int)ceil($version/5));
            $page = min($page,$last);
            $events = $log->join('users as u','u.id','=','h.actor_id')
                ->where('h.revision','<=',$version)->orderByDesc('h.revision')->forPage($page,5)
                ->get(['h.revision','h.operation','h.old_name','h.new_name','h.reason','h.recorded_at','u.name','h.actor_id'])
                ->map(fn($r)=>[
                    'version'=>(int)$r->revision,'action'=>$r->operation,
                    'before'=>$r->old_name,'after'=>$r->new_name,'reason'=>$r->reason,
                    'actor'=>$r->name.' (#'.$r->actor_id.')',
                    'when'=>CarbonImmutable::parse($r->recorded_at,'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i:s'),
                ])->all();
            return compact('version','events','page','last','id','kind')+[
                'name'=>$item->name,'active'=>(bool)$item->active,
            ]+$this->constraints($kind,$item);
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['catalogue'=>$message]);
    }

    public function save(int $actor, string $kind, array $input): array
    {
        [$table,$fk] = self::TYPES[$kind];
        $action = $input['action'];
        try {
            return DB::transaction(function () use ($actor,$table,$fk,$kind,$action,$input) {
                $this->admin($actor,true);
                // Lock this small list in ID order before checking dependencies or the last active option.
                $all = DB::table($table)->orderBy('id')->lockForUpdate()->get(['id','name','active'])->keyBy('id');
                $old = null;
                $version = 0;
                if ($action!=='add') {
                    $id = $input['id'];
                    $item = $all->get($id);
                    abort_unless($item,404);
                    $version = (int)DB::table('catalogue_changes')->where($fk,$id)->max('revision');
                    abort_if($input['version']!==$version,409,'The entry changed. Reopen it before saving.');
                    $old = $item->name;
                    $limits = $this->constraints($kind,$item);
                    if ($action==='rename' && $limits['rename']) $this->fail($limits['rename']);
                    if ($action==='disable' && $limits['blocked']) $this->fail(implode(' · ',$limits['blocked']));
                    if (($action==='enable' && $item->active) || ($action==='disable' && !$item->active)) {
                        $this->fail('This option already has that status.');
                    }
                }
                $name = $old;
                if (in_array($action,['add','rename'],true)) {
                    $name = trim(preg_replace('/\p{Z}+/u',' ',$input['name']));
                    if ($name===$old) $this->fail('Enter a different name.');
                    foreach ($all as $entry) {
                        if (($action==='add' || (int)$entry->id!==$id)
                            && mb_strtolower(trim($entry->name))===mb_strtolower($name)) {
                            $this->fail('That name already exists. Check inactive entries too.');
                        }
                    }
                }
                if ($action==='add') {
                    $id = DB::table($table)->insertGetId(['name'=>$name,'active'=>true]);
                } else {
                    $values = $action==='rename' ? ['name'=>$name] : ['active'=>$action==='enable'];
                    DB::table($table)->where('id',$id)->update($values);
                }
                $operation = match($action) {
                    'add'=>'Added','rename'=>'Renamed','disable'=>'Deactivated','enable'=>'Reactivated',
                };
                DB::table('catalogue_changes')->insert([
                    $fk=>$id,'actor_id'=>$actor,'revision'=>++$version,'operation'=>$operation,
                    'old_name'=>$old,'new_name'=>$name,'reason'=>trim($input['reason']),
                    'recorded_at'=>now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
                return compact('id','name','version','operation','kind');
            },3);
        } catch (UniqueConstraintViolationException) {
            abort(409,'That name or revision was already saved. Check the latest list.');
        }
    }
}
