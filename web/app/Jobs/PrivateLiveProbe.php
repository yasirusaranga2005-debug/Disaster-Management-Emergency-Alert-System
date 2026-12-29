<?php

namespace App\Jobs;

use App\Services\PrivateLive;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted,ShouldQueueAfterCommit};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\DatabaseJob;

final class PrivateLiveProbe implements ShouldQueueAfterCommit, ShouldBeEncrypted
{
    use Queueable;

    public int $tries=1;
    public int $timeout=15;

    public function __construct(
        private int $owner,
        private string $original,
        private string $receipt,
        private int $until,
    ) {}

    public function handle(Factory $factory): void
    {
        if (now()->timestamp >= $this->until) return;
        if (!($this->job instanceof DatabaseJob) || $this->job->getQueue() !== DmeasQueueProbe::LINE
            || !DmeasQueueProbe::isLoopback() || !preg_match('/\A[0-9a-f]{32}\z/',$this->receipt)) {
            throw new \RuntimeException('Check the private probe configuration.');
        }
        $account=PrivateLive::identity($this->owner);
        if (!$account || !hash_equals($account['channel'],$this->original)) return;
        try {
            $factory->connection('reverb')->broadcast(
                [new PrivateChannel($account['channel'])], 'dmeas.live.check', ['receipt'=>$this->receipt]
            );
        } catch (\Throwable) {
            throw new \RuntimeException('Private test delivery failed. Check the local Reverb server.');
        }
    }
}
