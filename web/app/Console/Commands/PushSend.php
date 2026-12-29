<?php

namespace App\Console\Commands;

use App\Services\PushDelivery;
use Illuminate\Console\Command;

final class PushSend extends Command
{
    protected $signature='dmeas:push-send';
    protected $description='Process a bounded batch of browser notifications';

    public function handle(PushDelivery $worker): int
    {
        if (!config('browser_push.enabled')) {
            $this->line('Browser push is off. In-app alerts remain available.');
            return self::SUCCESS;
        }
        try {
            $stats=$worker->run();
        } catch (\Throwable) {
            $this->error('Push unavailable. Check dmeas:push-setup --check, database permissions and migrations.');
            return self::FAILURE;
        }
        foreach ($stats as $name=>$count) $this->line("$name | $count");
        $this->line('Accepted by a push provider does not confirm a display or a read.');
        return $stats['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
