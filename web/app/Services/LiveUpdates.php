<?php

namespace App\Services;

use App\Jobs\{DmeasQueueProbe, LiveRefresh};
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\{DB, Log, Queue};

final class LiveUpdates
{
    public static function enabled(): bool
    {
        $key = config('broadcasting.connections.reverb.key');
        return config('dmeas_live.enabled') === true && DmeasQueueProbe::isLoopback()
            && is_string($key) && preg_match('/\A[a-zA-Z0-9_-]{1,150}\z/', $key)
            && config('queue.default') === 'database'
            && config('queue.connections.database.driver') === 'database'
            && config('queue.connections.database.queue') === DmeasQueueProbe::LINE;
    }

    // Durable state belongs to the existing application. Signals are best effort.
    public static function after(string $event, int $id = 0, int $other = 0): void
    {
        if (!self::enabled()) return;
        try {
            DB::afterCommit(static function () use ($event, $id, $other) {
                try {
                    $queue = Queue::connection('database');
                    if (!$queue instanceof DatabaseQueue) throw new \RuntimeException();
                    $queue->push(new LiveRefresh($event, $id, $other, now()->timestamp + 60),
                        '', DmeasQueueProbe::LINE);
                } catch (\Throwable) {
                    self::unavailable();
                }
            });
        } catch (\Throwable) {
            self::unavailable();
        }
    }

    private static function unavailable(): void
    {
        try {
            Log::warning('Live refresh unavailable. Scheduled page checks continue.');
        } catch (\Throwable) {}
    }
}
