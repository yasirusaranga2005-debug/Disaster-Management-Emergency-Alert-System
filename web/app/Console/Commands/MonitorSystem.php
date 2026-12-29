<?php

namespace App\Console\Commands;

use App\Services\HealthSample;
use App\Services\MonitoringLog;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class MonitorSystem extends Command
{
    protected $signature = 'dmeas:health-check {--demo-error} {--check-access}';
    protected $description = 'Record HTTP and database timings, or run a local monitoring check';

    public function handle(HealthSample $probe): int
    {
        if ($this->option('check-access')) return $this->permissions();
        if ($this->option('demo-error')) {
            if (!app()->environment('local', 'testing')) {
                $this->error('Only available in a local demo.');
                return self::FAILURE;
            }
            MonitoringLog::demo();
            $this->info('Training event saved. No fault was triggered.');
            return self::SUCCESS;
        }
        $row = $probe->take();
        $result = $probe->record($row);
        $this->line($result.' | HTTP '.$row['web_state'].' | Database '.($row['db_ok'] ? 'online' : 'unavailable'));
        if ($result === 'Buffered') {
            $this->error('Check database connection and INSERT permissions. The next check will retry.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    // A constant-false predicate makes these checks harmless even if a grant is too broad.
    private function permissions(): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->error('Use the MySQL application connection for this check.');
            return self::FAILURE;
        }
        $id = DB::selectOne('SELECT CURRENT_USER() AS account, DATABASE() AS db_name');
        $this->line($id->account.' / '.$id->db_name);
        if ($id->account !== 'dmeas_app@localhost' || $id->db_name !== 'dmeas_db') {
            $this->error('Expected dmeas_app@localhost and dmeas_db. No checks attempted.');
            return self::FAILURE;
        }
        $ok = true;
        foreach (['audit_logs','system_error_logs','system_health_checks'] as $table) {
            DB::table($table)->limit(1)->get();
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            if (!$columns) return self::FAILURE;
            $checks = ['DELETE'=>"DELETE FROM $table WHERE 1=0"];
            foreach ($columns as $column) {
                $col = DB::connection()->getQueryGrammar()->wrap($column);
                $checks['UPDATE '.$column] = "UPDATE $table SET $col=$col WHERE 1=0";
            }
            foreach ($checks as $label=>$sql) {
                try {
                    DB::statement($sql);
                    $this->error("Unexpected permission on $table for $label. No rows changed.");
                    $ok = false;
                } catch (QueryException $e) {
                    if (!in_array($e->errorInfo[1] ?? null, [1142,1143], true)) throw $e;
                    $this->info("$table | $label denied");
                }
            }
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
