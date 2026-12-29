<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BrowserPush as Push;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB};

final class BrowserPushController extends Controller
{
    private const HEADERS=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer'];

    private function actor(Request $r): int
    {
        abort_unless(Push::eligible($r->user()),403);
        abort_unless($r->expectsJson() && ($r->isMethod('get') || $r->isJson()),415);
        return (int)$r->user()->getKey();
    }

    private function device(Request $r,int $user)
    {
        return DB::table('push_devices')->where('user_id',$user)
            ->where('browser_hash',Push::browser($r))->where('expires_at','>',Push::now());
    }

    public function state(Request $r, Push $push)
    {
        $user=$this->actor($r);
        $key=$push->publicKey();
        $device=$this->device($r,$user)->first();
        $on=$key && $device && hash_equals($device->key_hash,hash('sha256',$key));
        $test=$on ? DB::table('push_deliveries')->where('device_id',$device->id)
            ->whereNull('event_id')->orderByDesc('id')->value('state') : null;
        return response()->json(['viewer'=>(string)$user,'key'=>$key,
            'registered'=>(bool)$device,'on'=>$on,'test'=>$test,
            'hash'=>$on?$device->endpoint_hash:null,
            'until'=>$on?\Carbon\CarbonImmutable::parse($device->expires_at,'UTC')->setTimezone('Asia/Colombo')
                ->format('d M Y, H:i'):null],200,self::HEADERS);
    }

    public function subscribe(Request $r, Push $push)
    {
        $user=$this->actor($r);
        $key=$push->publicKey();
        abort_unless($key,503);
        // Never flash a subscription to the session. Only accept fields used by this endpoint.
        $input=$r->json()->all();
        $ok=validator($input,[
            'consent'=>['required','accepted'],
            'endpoint'=>['required','string','max:2048'],
            'keys'=>['required','array:auth,p256dh'],
            'keys.p256dh'=>['required','string','max:90'],
            'keys.auth'=>['required','string','max:25'],
        ])->passes();
        abort_unless($ok && !$r->query() && !array_diff(array_keys($input),['keys','consent','endpoint']),422);
        abort_unless(Push::supported($input['endpoint']) && Push::keyBytes($input['keys']['auth'],16)
            && Push::keyBytes($input['keys']['p256dh'],65),422);
        $endpoint=hash('sha256',$input['endpoint']);
        $browser=Push::browser($r);
        $token=bin2hex(random_bytes(32));
        $cipher=Crypt::encryptString(json_encode(['endpoint'=>$input['endpoint'],'keys'=>$input['keys']],JSON_THROW_ON_ERROR));
        try {
            $created=DB::transaction(function () use($user,$endpoint,$key,$token,$browser,$cipher) {
                $account=User::whereKey($user)->lockForUpdate()->first();
                abort_unless($account && Push::eligible($account),403);
                $existing=DB::table('push_devices')->where('endpoint_hash',$endpoint)->lockForUpdate()->first();
                if ($existing && $existing->expires_at>Push::now()) {
                    abort_unless($browser===$existing->browser_hash && (int)$existing->user_id===$user
                        && $existing->key_hash===hash('sha256',$key),409);
                    return false;
                }
                if ($existing) DB::table('push_devices')->where('id',$existing->id)->delete();
                if ($browser) DB::table('push_devices')->where('browser_hash',$browser)->delete();
                abort_if(DB::table('push_devices')->where('user_id',$user)->where('expires_at','>',Push::now())->count()>=5,429);
                DB::table('push_devices')->insert([
                    'user_id'=>$user,'browser_hash'=>hash('sha256',$token),'endpoint_hash'=>$endpoint,
                    'key_hash'=>hash('sha256',$key),'subscription'=>$cipher,
                    'enabled_at'=>Push::now(),'expires_at'=>now('UTC')->addDay()->format('Y-m-d H:i:s.u'),
                ]);
                return true;
            },3);
        } catch (UniqueConstraintViolationException) { abort(409); }
        $reply=response()->json(['enabled'=>true],$created?201:200,self::HEADERS);
        if (!$created) return $reply;
        $r->session()->put(Push::COOKIE,$token);
        return $reply->cookie(Push::COOKIE,$token,1440,'/',null,$r->isSecure(),true,false,'lax');
    }

    public function stop(Request $r)
    {
        $user=$this->actor($r);
        $this->device($r,$user)->delete();
        $r->session()->forget(Push::COOKIE);
        return response()->json(['enabled'=>false],200,self::HEADERS)->withoutCookie(Push::COOKIE,'/');
    }

    public function probe(Request $r,Push $push)
    {
        $user=$this->actor($r);
        abort_unless($push->publicKey(),503);
        $made=DB::transaction(function () use($r,$user,$push) {
            $device=$this->device($r,$user)->where('key_hash',hash('sha256',$push->publicKey()))->lockForUpdate()->first();
            abort_unless($device,409);
            if (DB::table('push_deliveries')->where('device_id',$device->id)->whereNull('event_id')
                ->whereIn('state',['queued','sending','retry'])->where('expires_at','>',Push::now())->exists()) return false;
            $now=Push::now();
            DB::table('push_deliveries')->insert(['device_id'=>$device->id,'event_id'=>null,
                'state'=>'queued','changed_at'=>$now,'next_at'=>now('UTC')->addSeconds(15)->format('Y-m-d H:i:s.u'),
                'expires_at'=>now('UTC')->addMinutes(3)->format('Y-m-d H:i:s.u')]);
            return true;
        });
        return response()->json(['queued'=>$made],202,self::HEADERS);
    }
}
