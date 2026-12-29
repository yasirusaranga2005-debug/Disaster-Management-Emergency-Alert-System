<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class CheckHistoryAccess extends Command
{
    protected $signature = 'dmeas:history-access';
    protected $description = 'Check MySQL UPDATE and DELETE denials for retained incident records using zero-row statements';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->error('Run this check with the MySQL application account.');
            return self::FAILURE;
        }
        $who = DB::selectOne('SELECT CURRENT_USER() AS account, DATABASE() AS db_name');
        $this->line($who->account.' / '.$who->db_name);
        if ($who->account !== 'dmeas_app@localhost' || $who->db_name !== 'dmeas_db') {
            $this->error('Unexpected connection. No permission tests were run.');
            return self::FAILURE;
        }
        $ok = true;
        foreach (['incidents','incident_media','status_events','verifications','verified_zones',
            'referrals','automatic_referrals','referral_receipts','assignments','assignment_events',
            'assignment_releases','incident_corrections'] as $table) {
            DB::table($table)->whereRaw('1=0')->get();
            $cols = DB::getSchemaBuilder()->getColumnListing($table);
            if (!$cols) {
                $this->error("Cannot inspect $table.");
                return self::FAILURE;
            }
            $queries = ['DELETE'=>"DELETE FROM $table WHERE 1=0"];
            foreach ($cols as $column) {
                $col = DB::connection()->getQueryGrammar()->wrap($column);
                $queries['UPDATE '.$column] = "UPDATE $table SET $col=$col WHERE 1=0";
            }
            $unexpected = [];
            foreach ($queries as $label=>$sql) {
                try {
                    DB::statement($sql);
                    $unexpected[] = $label;
                } catch (QueryException $e) {
                    if (!in_array($e->errorInfo[1] ?? null,[1142,1143],true)) throw $e;
                }
            }
            if ($unexpected) {
                $ok = false;
                $this->error($table.' | Unexpected permission for '.implode(', ',$unexpected).'. Zero rows changed.');
            } else {
                $this->info($table.' | UPDATE and DELETE denied');
            }
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
