<?php

namespace App\Console\Commands;

use App\Jobs\DmeasQueueProbe;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\{DB, Queue};

final class DmeasQueueCheck extends Command
{
    protected $signature = 'dmeas:queue-check {--probe= : Random 32-character ID supplied by verify.cjs}';
    protected $description = 'Check local job permissions. Only --probe queues a synthetic WebSocket test.';

    public function handle(): int
    {
        try {
            return $this->check();
        } catch (QueryException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0);
            $this->error("Database check failed ($code). Check migrations, grants and the local connection.");
        } catch (\Throwable $e) {
            $this->error('Check local configuration and autoloading. No secrets are included here.');
        }
        return self::FAILURE;
    }

    private function check(): int
    {
        $ref = $this->option('probe');
        if ($ref !== null && !preg_match('/^[0-9a-f]{32}$/D', $ref)) {
            $this->error('Use verify.cjs for a probe.');
            return self::FAILURE;
        }
        if (app()->environment('local')) {
            $db = config('database.connections.mysql');
            if (config('database.default') !== 'mysql' || !in_array($db['host'] ?? '', ['127.0.0.1','localhost'], true)
                || ($db['database'] ?? '') !== 'dmeas_db' || ($db['username'] ?? '') !== 'dmeas_app'
                || (int) ($db['port'] ?? 0) !== 3306 || !empty($db['unix_socket'])
                || !empty($db['url']) || !empty($db['read']) || !empty($db['write']) || !empty($db['prefix'])) {
                $this->error('Use local dmeas_db with the regular dmeas_app account.');
                return self::FAILURE;
            }
            $who = DB::selectOne('SELECT CURRENT_USER() AS acct, DATABASE() AS db_name');
            if ($who->acct !== 'dmeas_app@localhost' || $who->db_name !== 'dmeas_db') {
                $this->error('Unexpected MySQL identity.');
                return self::FAILURE;
            }
        } elseif (!app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:' || config('database.connections.sqlite.url')) {
            $this->error('Local demo only.');
            return self::FAILURE;
        }

        $default = config('database.default');
        $settings = config('queue.connections.database');
        if (config('queue.default') !== 'database' || ($settings['driver'] ?? '') !== 'database'
            || ($settings['connection'] ?? $default) !== $default || ($settings['table'] ?? '') !== 'jobs'
            || ($settings['queue'] ?? '') !== DmeasQueueProbe::LINE
            || config('queue.failed.driver') !== 'database-uuids' || config('queue.failed.table') !== 'failed_jobs'
            || (config('queue.failed.database') ?? $default) !== $default) {
            $this->error('Check QUEUE_CONNECTION=database, DB_QUEUE=dmeas-live and the default database tables. Clear cached configuration.');
            return self::FAILURE;
        }
        if (!DmeasQueueProbe::isLoopback()) {
            $this->error('Check BROADCAST_CONNECTION=reverb and the local Reverb HTTP endpoint.');
            return self::FAILURE;
        }

        // Zero-row statements. No existing job or payload is read, updated or deleted.
        DB::select('SELECT id, queue, payload, attempts, reserved_at, available_at, created_at FROM jobs WHERE 1=0');
        DB::statement("INSERT INTO jobs (queue,payload,attempts,reserved_at,available_at,created_at)
            SELECT 'probe','{}',0,NULL,0,0 WHERE 1=0");
        DB::statement('UPDATE jobs SET reserved_at=NULL, attempts=0 WHERE 1=0');
        DB::statement('DELETE FROM jobs WHERE 1=0');
        DB::statement("INSERT INTO failed_jobs (uuid,connection,queue,payload,exception,failed_at)
            SELECT 'probe','database','dmeas-live','{}','probe',CURRENT_TIMESTAMP WHERE 1=0");
        $this->info('Queue preflight OK | database / dmeas-live | jobs and failed_jobs');

        if ($ref === null) {
            $this->line('No job sent. Run verify.cjs while composer run dev is running.');
            return self::SUCCESS;
        }
        $connection = Queue::connection('database');
        if (!$connection instanceof DatabaseQueue) {
            $this->error('Expected Laravel DatabaseQueue.');
            return self::FAILURE;
        }
        $receipt = bin2hex(random_bytes(16));
        $connection->push(new DmeasQueueProbe($ref, $receipt, now()->addSeconds(60)->timestamp));
        $this->line('DMEAS_QUEUED='.$receipt);
        return self::SUCCESS;
    }
}
