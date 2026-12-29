<?php

namespace App\Jobs;

use App\Services\{LiveAudience, LiveUpdates};
use Illuminate\Contracts\Broadcasting\Factory;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\DatabaseJob;

final class LiveRefresh implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 20;

    public function __construct(
        private string $event,
        private int $reference,
        private int $other,
        private int $expires,
    ) {}

    public function handle(Factory $factory, LiveAudience $audience): void
    {
        if (now()->timestamp >= $this->expires || !LiveUpdates::enabled()) return;
        if (!($this->job instanceof DatabaseJob) || $this->job->getQueue() !== DmeasQueueProbe::LINE) {
            throw new \RuntimeException('Use the local DMEAS database queue.');
        }
        try {
            foreach ($audience->batches($this->event, $this->reference, $this->other) as [$scope, $channels]) {
                if (now()->timestamp >= $this->expires) return;
                $factory->connection('reverb')->broadcast($channels, 'dmeas.refresh', ['scope' => $scope]);
            }
        } catch (\Throwable) {
            // Do not copy transport diagnostics, query bindings or auth headers into failed_jobs.
            throw new \RuntimeException('Live refresh failed. Check the local queue and Reverb.');
        }
    }
}
