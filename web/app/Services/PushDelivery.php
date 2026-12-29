<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Psr\Http\Client\ClientInterface;

final class PushDelivery
{
    public function __construct(private BrowserPush $push) {}

    private function devices(string $key): Builder
    {
        return DB::table('push_devices as p')->join('users as u','u.id','=','p.user_id')
            ->join('roles as r','r.id','=','u.role_id')->where('r.code','civilian')
            ->whereNotNull('u.email_verified_at')->where('u.active',true)
            ->where('p.key_hash',hash('sha256',$key))->where('p.expires_at','>',BrowserPush::now());
    }

    // The committed in-app feed is the source of truth. An outage here cannot
    // delay an officer decision or cause a second round of location matching.
    private function eligible(string $key): Builder
    {
        return $this->devices($key)->join('local_alerts as a','a.user_id','=','p.user_id')
            ->join('verifications as v','v.id','=','a.verification_id')
            ->join('status_events as s','s.incident_id','=','v.incident_id')
            ->where('v.decision','Verified')->whereColumn('a.read_sequence','<','s.sequence_no')
            ->whereColumn('s.recorded_at','>','p.enabled_at')
            ->where('s.recorded_at','>',now('UTC')->subMinutes(10)->format('Y-m-d H:i:s.u'))
            ->where('s.recorded_at','<=',BrowserPush::now())
            ->whereIn('s.status',[...ResponseProgress::ROUTABLE,ResponseProgress::CONTROLLED,'Closed'])
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('verifications as nv')
                ->whereColumn('nv.incident_id','v.incident_id')->whereColumn('nv.revision','>','v.revision'))
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('status_events as ns')
                ->whereColumn('ns.incident_id','s.incident_id')->whereColumn('ns.sequence_no','>','s.sequence_no'));
    }

    private function collect(string $key): void
    {
        $items=$this->eligible($key)->whereNotExists(fn($q)=>$q->selectRaw('1')->from('push_deliveries as sent')
            ->whereColumn('sent.device_id','p.id')->whereColumn('sent.event_id','s.id'))
            ->orderBy('s.id')->orderBy('p.id')->limit(120)
            ->get(['p.id as device_id','s.id as event_id','s.recorded_at']);
        $now=BrowserPush::now();
        foreach ($items as $item) {
            try {
                DB::table('push_deliveries')->insert([
                    'device_id'=>$item->device_id,'event_id'=>$item->event_id,'state'=>'queued',
                    'next_at'=>$now,'changed_at'=>$now,
                    'expires_at'=>CarbonImmutable::parse($item->recorded_at,'UTC')->addMinutes(10)->format('Y-m-d H:i:s.u'),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Another worker already staged this event.
            } catch (\Illuminate\Database\QueryException $e) {
                if (DB::table('push_devices')->where('id',$item->device_id)->exists()) throw $e;
            }
        }
    }

    private function jobs(): Builder
    {
        return DB::table('push_deliveries')->whereIn('state',['queued','retry','sending']);
    }

    public function run(?ClientInterface $client=null): array
    {
        $key=$this->push->publicKey();
        if (!$key) throw new \RuntimeException('Browser push is unavailable.');
        $sender=$this->push->sender($client);
        $now=BrowserPush::now();
        DB::table('push_devices')->where('expires_at','<=',$now)->delete();
        $this->jobs()->where('expires_at','<=',$now)->update(['state'=>'expired','changed_at'=>$now]);
        $this->jobs()->where('attempts','>=',4)->where('next_at','<=',$now)->update(['state'=>'failed','changed_at'=>$now]);
        $this->collect($key);
        $stats=['accepted'=>0,'retry'=>0,'failed'=>0,'retired'=>0,'skipped'=>0];
        $rows=$this->jobs()->where('next_at','<=',$now)->where('expires_at','>',$now)
            ->orderBy('next_at')->orderBy('id')->limit(12)->get();
        foreach ($rows as $row) {
            $now=BrowserPush::now();
            $attempt=$row->attempts+1;
            // Conditional claim with a short lease. No DB locks are held over HTTP.
            if (!$this->jobs()->where('id',$row->id)->where('attempts',$row->attempts)
                ->where('next_at','<=',$now)->where('expires_at','>',$now)->update([
                    'state'=>'sending','attempts'=>$attempt,'changed_at'=>$now,
                    'next_at'=>now('UTC')->addSeconds(45)->format('Y-m-d H:i:s.u')])) continue;
            $source=$row->event_id===null ? $this->devices($key) : $this->eligible($key)->where('s.id',$row->event_id);
            $device=$source->where('p.id',$row->device_id)->first(['p.subscription','p.expires_at']);
            $state='skipped'; $code=0; $next=BrowserPush::now();
            if ($device) {
                $ttl=CarbonImmutable::parse(min($row->expires_at,$device->expires_at),'UTC')->timestamp-now('UTC')->timestamp;
                if ($ttl>0) {
                    try {
                        [$code,$retry]=$this->push->transmit($sender,$device->subscription,$row->event_id===null,$ttl);
                    } catch (\Throwable) {
                        // Never log the exception body, endpoint, device credentials or signing material.
                        $code=0;
                        $retry=0;
                    }
                    if (in_array($code,[404,410],true)) {
                        DB::table('push_devices')->where('id',$row->device_id)->delete();
                        $stats['retired']++;
                        continue;
                    }
                    $state=($code>=200 && $code<300) ? 'accepted' : 'failed';
                    if ($attempt<4 && (!$code || $code>=500 || in_array($code,[408,429],true))) {
                        $next=now('UTC')->addSeconds(min(3600,max([1=>15,2=>45,3=>90][$attempt],$retry)))->format('Y-m-d H:i:s.u');
                        if ($next<min($row->expires_at,$device->expires_at)) $state='retry';
                    }
                }
            }
            DB::table('push_deliveries')->where('id',$row->id)->where('state','sending')
                ->where('attempts',$attempt)->update(['state'=>$state,'changed_at'=>BrowserPush::now(),
                    'next_at'=>$next,'http_code'=>$code ?: null]);
            $stats[$state]++;
        }
        return $stats;
    }
}
