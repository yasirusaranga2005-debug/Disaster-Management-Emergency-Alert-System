<?php

namespace App\Http\Controllers;

use App\Jobs\{DmeasQueueProbe,PrivateLiveProbe};
use App\Services\PrivateLive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Queue\DatabaseQueue;

final class PrivateLiveCheckController extends Controller
{
    private function context(Request $request): array
    {
        abort_unless(app()->environment('local','testing')
            && in_array($request->ip(),['::1','127.0.0.1'],true)
            && in_array($request->getHost(),['127.0.0.1','localhost'],true),404);
        $account=PrivateLive::identity((int)$request->user('web')->getAuthIdentifier(),$request);
        abort_unless($account,403);
        $key=config('broadcasting.connections.reverb.key');
        abort_unless(DmeasQueueProbe::isLoopback() && is_string($key) && $key!==''
            && config('queue.default')==='database'
            && config('queue.connections.database.queue')===DmeasQueueProbe::LINE,503);
        return $account;
    }

    public function show(Request $request)
    {
        $account=$this->context($request);
        return response()->view('dmeas-live-check',[
            'role'=>PrivateLive::ROLES[$account['role']],
            'channel'=>'private-'.$account['channel'],
            'publicKey'=>config('broadcasting.connections.reverb.key'),
            'port'=>(int)config('broadcasting.connections.reverb.options.port'),
        ])->header('Cache-Control','private, no-store')->header('Referrer-Policy','no-referrer')
          ->header('X-Frame-Options','DENY');
    }

    public function probe(Request $request)
    {
        $account=$this->context($request);
        $csrf=$request->header('X-CSRF-TOKEN');
        abort_unless(is_string($csrf) && $csrf!=='' && hash_equals((string)$request->session()->token(),$csrf),419);
        // Only compare the page context. No recipient or message is accepted from the browser.
        $page=$request->input('page');
        abort_unless(array_keys($request->all())===['page'] && is_string($page)
            && hash_equals('private-'.$account['channel'],$page),403);
        $receipt=bin2hex(random_bytes(16));
        try {
            $queue=Queue::connection('database');
            if (!$queue instanceof DatabaseQueue) throw new \RuntimeException();
            $queue->push(new PrivateLiveProbe((int)$request->user('web')->getAuthIdentifier(),
                $account['channel'],$receipt,now()->addSeconds(60)->timestamp), '', DmeasQueueProbe::LINE);
        } catch (\Throwable) {
            return response()->json(['error'=>'Queue unavailable'],503,['Cache-Control'=>'private, no-store']);
        }
        return response()->json(['receipt'=>$receipt],202,['Cache-Control'=>'private, no-store']);
    }
}
