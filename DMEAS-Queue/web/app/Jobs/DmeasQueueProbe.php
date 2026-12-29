<?php

namespace App\Jobs;

use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted, ShouldQueueAfterCommit};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\DatabaseJob;
use RuntimeException;

final class DmeasQueueProbe implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    use Queueable;

    public const LINE = 'dmeas-live';
    public int $tries = 1;
    public int $timeout = 15;

    public function __construct(
        private string $ref,
        private string $receipt,
        private int $expires
    ) {}

    public static function isLoopback(): bool
    {
        $options = config('broadcasting.connections.reverb.options', []);
        return app()->environment('local', 'testing')
            && config('broadcasting.default') === 'reverb'
            && config('broadcasting.connections.reverb.driver') === 'reverb'
            && ($options['host'] ?? null) === '127.0.0.1'
            && ($options['scheme'] ?? null) === 'http'
            && (int) ($options['port'] ?? 0) > 0
            && (int) ($options['port'] ?? 0) <= 65535;
    }

    public function handle(Factory $broadcast): void
    {
        // A late probe is harmless. No incident, account, location, device or auth data.
        if (now()->timestamp > $this->expires) return;
        if (!($this->job instanceof DatabaseJob) || $this->job->getQueue() !== self::LINE
            || !self::isLoopback() || !preg_match('/^[0-9a-f]{32}$/D', $this->ref)
            || !preg_match('/^[0-9a-f]{32}$/D', $this->receipt)) {
            throw new RuntimeException('Check local queue and Reverb settings.');
        }
        try {
            $broadcast->connection('reverb')->broadcast(
                ['dmeas-probe-'.$this->ref], 'dmeas.queue.probe', ['receipt' => $this->receipt]
            );
        } catch (\Throwable) {
            throw new RuntimeException('Local Reverb did not accept the queue probe.');
        }
    }
}
