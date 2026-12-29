<?php
declare(strict_types=1);

namespace Dmeas\Recovery;

use RuntimeException;

// The source is intentionally fixed. The kit never takes an SQL file or database name from the user.
const SOURCE_DB = 'dmeas_db';
const REQUIRED = [
    'users','roles','districts','disaster_categories','incidents','incident_media','status_events',
    'verifications','verified_zones','authorities','routing_rules','officer_authorities','referrals',
    'response_teams','team_members','assignments','assignment_releases','assignment_events',
    'response_versions','automatic_referrals','referral_receipts','alert_locations','local_alerts',
    'resource_versions','communication_posts','communication_receipts','audit_logs',
    'system_health_checks','system_error_logs','incident_corrections','catalogue_changes',
    'push_devices','push_deliveries','assignment_tracking','migrations',
];
function ensure(bool $ok, string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function targetGuard(string $name): void
{
    ensure(preg_match('/\Admeas_drill_[a-f0-9]{24}\z/D', $name) === 1 && $name !== SOURCE_DB,
        'Invalid scratch schema name.');
}

function metadataQuery(): string
{
    return <<<'SQL'
SELECT 'SERVER', VERSION(), DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME,
 (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='dmeas_db'),
 (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA='dmeas_db'),
 (SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA='dmeas_db'),
 (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA='dmeas_db' AND REFERENCED_TABLE_SCHEMA <> 'dmeas_db')
FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='dmeas_db';
SELECT 'COL', t.TABLE_NAME, t.TABLE_TYPE, COALESCE(t.ENGINE,'none'), c.COLUMN_NAME,
 IF(c.COLUMN_KEY='PRI',1,0)
FROM information_schema.TABLES t
JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
WHERE t.TABLE_SCHEMA='dmeas_db' ORDER BY t.TABLE_NAME,c.ORDINAL_POSITION;
SQL;
}

function readStructure(string $output): array
{
    $lines = preg_split('/\r?\n/',rtrim($output,"\r\n"));
    $head = explode("\t",array_shift($lines));
    ensure(count($head)===8 && $head[0]==='SERVER', 'Source schema dmeas_db is missing or metadata is unavailable.');
    ensure((bool)preg_match('/^8\.4\.[0-9]+/', $head[1]) && stripos($head[1],'MariaDB')===false,
        'Use the local MySQL 8.4 demo server.');
    ensure((bool)preg_match('/^[a-z0-9_]+$/iD',$head[2]) && (bool)preg_match('/^[a-z0-9_]+$/iD',$head[3]),
        'Unexpected schema character set or collation.');
    ensure(array_slice($head,4)===['0','0','0','0'],
        'This drill is for tables only. Extra routines, events, triggers or cross-schema keys detected.');
    $tables=[];
    foreach ($lines as $line) {
        $v=explode("\t",$line);
        ensure(count($v)===6 && $v[0]==='COL' && $v[2]==='BASE TABLE' && $v[3]==='InnoDB',
            'Only InnoDB base tables are supported. Check for views or a different engine.');
        [$tag,$table,$kind,$engine,$column,$pk]=$v;
        foreach ([$table,$column] as $word) ensure((bool)preg_match('/^[a-z_][a-z0-9_]{0,63}$/iD',$word),
            'Unexpected table or column identifier.');
        $tables[$table]['columns'][]=$column;
        if ($pk==='1') $tables[$table]['pk'][]=$column;
    }
    $missing=array_diff(REQUIRED,array_keys($tables));
    ensure(!$missing,'Missing DMEAS tables: '.implode(', ',$missing).'. Check your Step 48 setup.');
    foreach ($tables as $table=>$meta) ensure(!empty($meta['pk']),"A primary key is required for $table.");
    return ['version'=>$head[1],'charset'=>$head[2],'collation'=>$head[3],'tables'=>$tables];
}

function inspectBackup(string $path, array $tables): void
{
    $stream=fopen($path,'rb');
    ensure(is_resource($stream),'Cannot read the new dump.');
    $seen=[];
    $inside=false;
    try {
        while (($line=fgets($stream))!==false) {
            $s=trim($line);
            if ($s==='') continue;
            if ($inside) {
                if (str_ends_with($s,';')) {
                    ensure(str_starts_with($s,') ENGINE=InnoDB '),'Unexpected end of table definition.');
                    $inside=false;
                } else {
                    ensure(preg_match('/^(?:\x60|PRIMARY KEY |UNIQUE KEY |KEY |CONSTRAINT |FULLTEXT KEY |SPATIAL KEY |CHECK )/i',$s)===1,
                        'Unexpected line in table definition.');
                    ensure(!preg_match('/\bREFERENCES\s+\x60?[a-z0-9_]+\x60?\s*\./i',$s),'Cross-schema reference in backup.');
                }
                continue;
            }
            if (preg_match('/^CREATE TABLE \x60([A-Za-z_0-9]+)\x60 \($/D',$s,$m)) {
                ensure(isset($tables[$m[1]]) && !isset($seen[$m[1]]),'Unexpected table in dump.');
                $seen[$m[1]]=true;
                $inside=true;
            } elseif (preg_match('/^INSERT INTO \x60([A-Za-z_0-9]+)\x60 (?:\(|VALUES )/',$s,$m)) {
                ensure(isset($seen[$m[1]]) && str_ends_with($s,';'),'Incomplete or unexpected data block.');
            } else {
                // mysqldump writes versioned session SET statements around the DDL.
                ensure((bool)preg_match('~^(?:/\*![0-9]+ +SET [^;]*\*/|SET [^;]*);$~iD',$s)
                    && !preg_match('/\b(?:GLOBAL|PERSIST|SQL_LOG_BIN|GTID_PURGED)\b/i',$s),
                    'Unexpected SQL directive. No restore attempted.');
            }
        }
        ensure(feof($stream) && !$inside && count($seen)===count($tables),'Truncated backup or missing tables.');
    } finally { fclose($stream); }
}

function comparisonQuery(string $target, string $table, array $meta): string
{
    targetGuard($target);
    $source = SOURCE_DB;
    $q=chr(96);
    $t=$q.$table.$q;
    $pk=$meta['pk'];
    $join=implode(' AND ',array_map(fn($c)=>"a.$q$c$q = b.$q$c$q",$pk));
    $same=implode(' AND ',array_map(fn($c)=>"(CAST(a.$q$c$q AS BINARY) <=> CAST(b.$q$c$q AS BINARY))",$meta['columns']));
    // Equal counts and a matching row for every source PK rule out extra destination rows.
    $first=$q.$pk[0].$q;
    return "SHOW CREATE TABLE $source.$t;\nSHOW CREATE TABLE $target.$t;\n".
        "SELECT 'CHECK', '$table', (SELECT COUNT(*) FROM $source.$t), (SELECT COUNT(*) FROM $target.$t), ".
        "COUNT(*) FROM $source.$t AS a LEFT JOIN $target.$t AS b ON $join ".
        "WHERE b.$first IS NULL OR NOT ($same);\n";
}

function writeRestore($out, $dump, string $target, array $info): void
{
    targetGuard($target);
    $put=static function(string $data) use($out): void {
        ensure(fwrite($out,$data)===strlen($data),'Could not write scratch input. Check disk space.');
    };
    // No IF NOT EXISTS and no --force. A failed CREATE stops the noninteractive client.
    $put("CREATE DATABASE $target CHARACTER SET ".$info['charset']." COLLATE ".$info['collation'].";\n");
    $put("USE $target;\n");
    $bytes=fstat($dump)['size'];
    ensure($bytes>0 && stream_copy_to_stream($dump,$out)===$bytes,'Incomplete SQL copy.');
    $put("\nSET SESSION FOREIGN_KEY_CHECKS=1;\nSET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ;\n");
    $put("START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;\n");
    $put("SELECT 'TARGET', DATABASE(), COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE();\n");
    foreach ($info['tables'] as $table=>$meta) $put(comparisonQuery($target,$table,$meta));
    $put("COMMIT;\n");
    // This name is generated in memory, guarded and created in the same batch.
    $put("DROP DATABASE $target;\nSELECT 'SCRATCH_REMOVED';\n");
    ensure(fflush($out),'Unable to flush temporary input.');
}

function evaluate(string $raw, array $tables, string $target): array
{
    targetGuard($target);
    $lines=preg_split('/\r?\n/',rtrim($raw,"\r\n"));
    ensure(array_shift($lines)==="TARGET\t$target\t".count($tables),'Wrong target, table count mismatch or unexpected client output.');
    ensure(array_pop($lines)==='SCRATCH_REMOVED','Scratch cleanup was not confirmed.');
    ensure(count($lines)===3*count($tables),'Incomplete comparison results.');
    $rows=[];
    $sum=0;
    $ok=true;
    foreach ($tables as $table=>$_) {
        $sourceDdl=array_shift($lines);
        $destDdl=array_shift($lines);
        $v=explode("\t",array_shift($lines));
        ensure(str_starts_with($sourceDdl,$table."\tCREATE TABLE ") && str_starts_with($destDdl,$table."\tCREATE TABLE ")
            && count($v)===5 && $v[0]==='CHECK' && $v[1]===$table && ctype_digit($v[2]) && ctype_digit($v[3]) && ctype_digit($v[4]),
            'Unexpected comparison output.');
        $schema=$sourceDdl===$destDdl;
        $match=$schema && $v[2]===$v[3] && $v[4]==='0';
        $ok=$ok && $match;
        $sum+=(int)$v[2];
        $rows[]=[$table,$v[2],$v[3],$v[4],$schema?'YES':'NO',$match?'PASS':'FAIL'];
    }
    return ['rows'=>$rows,'total'=>$sum,'ok'=>$ok];
}
