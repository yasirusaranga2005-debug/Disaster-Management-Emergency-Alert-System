<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class CheckCatalogueAccess extends Command
{
    protected $signature = 'dmeas:catalogue-access';
    protected $description = 'Verify the reporting list permissions without changing any rows';

    public function handle(): int
    {
        if (DB::getDriverName()!=='mysql') {
            $this->error('Use the MySQL application account.');
            return self::FAILURE;
        }
        $who = DB::selectOne('SELECT CURRENT_USER() AS account, DATABASE() AS db_name');
        $this->line($who->account.' / '.$who->db_name);
        if ($who->account!=='dmeas_app@localhost' || $who->db_name!=='dmeas_db') {
            $this->error('Unexpected connection. Stopped before permission checks.');
            return self::FAILURE;
        }
        $ok = true;
        foreach (['districts','disaster_categories','catalogue_changes'] as $table) {
            $columns = DB::getSchemaBuilder()->getColumnListing($table);
            if (!$columns) {
                $this->error("Cannot read $table.");
                return self::FAILURE;
            }
            $history = $table==='catalogue_changes';
            $tests = [
                'SELECT'=>["SELECT * FROM $table WHERE 1=0",true],
                'DELETE'=>["DELETE FROM $table WHERE 1=0",false],
            ];
            $insert = [];
            foreach ($columns as $column) {
                $col = DB::connection()->getQueryGrammar()->wrap($column);
                if ($column!=='id') $insert[]=$col;
                $tests['UPDATE '.$column] = ["UPDATE $table SET $col=$col WHERE 1=0",
                    !$history && in_array($column,['name','active'],true)];
            }
            $list = implode(',',$insert);
            $tests['INSERT'] = ["INSERT INTO $table ($list) SELECT $list FROM $table WHERE 1=0",true];
            $passed = true;
            foreach ($tests as $label=>[$sql,$expected]) {
                try {
                    if ($label==='SELECT') DB::select($sql);
                    else DB::statement($sql);
                    $allowed = true;
                } catch (QueryException $e) {
                    if (!in_array($e->errorInfo[1] ?? null,[1142,1143],true)) throw $e;
                    $allowed = false;
                }
                if ($allowed!==$expected) {
                    $this->error($table.' | '.$label.($allowed?' unexpectedly allowed':' denied but needed'));
                    $passed = $ok = false;
                }
            }
            if ($passed) $this->info($table.' | OK');
        }
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
