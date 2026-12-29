<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

// Activity hints only. Session revocation always uses the web guard and auth.session.
final class ProfileSessions
{
    private static function label(Request $request): string
    {
        $agent = substr((string)$request->userAgent(),0,500);
        $browser = 'Browser';
        foreach (['Edg/'=>'Edge','OPR/'=>'Opera','Firefox/'=>'Firefox','FxiOS/'=>'Firefox',
            'CriOS/'=>'Chrome','Chrome/'=>'Chrome','Safari/'=>'Safari'] as $part=>$name) {
            if (str_contains($agent,$part)) { $browser=$name; break; }
        }
        foreach (['iPhone','iPad','Android','Windows','Macintosh','Linux'] as $os) {
            if (str_contains($agent,$os)) return $browser.' on '.($os==='Macintosh'?'macOS':$os);
        }
        return $browser;
    }

    public static function record(Request $r,User $u,bool $forget=false): ?array
    {
        $now=now()->timestamp;
        $ttl=max(1,(int) config('session.lifetime',120))*60;
        $secret=(string)config('app.key');
        $key='dmeas-profile-'.hash_hmac('sha256',$u->id.'|'.$u->getAuthPassword().'|'.$u->email,$secret);
        $id=hash_hmac('sha256',$r->session()->getId(),$secret);
        try {
            $cache=Cache::store(app()->environment('testing')?'array':'file');
            $change=static function (array $records) use ($r,$id,$now,$ttl,$forget) {
                $records=array_filter($records,fn($item)=>$item['at']>$now-$ttl);
                if ($forget) unset($records[$id]);
                else $records[$id]=['device'=>self::label($r),'at'=>$now];
                uasort($records,fn($a,$b)=>$b['at']<=>$a['at']);
                return array_slice($records,0,12,true);
            };
            $records=$cache->get($key,[]);
            if ($forget || ($records[$id]['at']??0)<=$now-min(30,(int)($ttl/2))) {
                $records=$cache->lock($key.'.write',4)->get(function () use ($cache,$key,$ttl,$change) {
                    $records=$change($cache->get($key,[]));
                    if (!$cache->put($key,$records,$ttl)) return null;
                    return $records;
                });
                if (!is_array($records)) return null;
            } else $records=$change($records);
            $list=[];
            foreach ($records as $token=>$item) $list[]=$item+['current'=>$token===$id];
            return $list;
        } catch (\Throwable) {
            return null; // A cache outage must not interrupt authentication or sign-out.
        }
    }
}
