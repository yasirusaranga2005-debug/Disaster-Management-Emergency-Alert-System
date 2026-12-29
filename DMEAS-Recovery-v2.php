<?php
declare(strict_types=1);
namespace Dmeas\Recovery;

use Throwable;
use RuntimeException;
if (PHP_SAPI!=='cli') exit(1);

// Step 50B v2. Standalone Windows CLI for the local DMEAS MySQL 8.4 demo only.
// --check inspects the native tools without logging in.
// --run creates a private SQL export, restores into a new same-server scratch database,
// compares its schema and data, then removes that scratch database in the same batch.
// Pause application writes first. Keep the generated SQL files private.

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

// Compare resolved values in addition to SHOW CREATE TABLE, using the same server/session.
// HEX and an explicit NULL marker prevent ambiguity with whitespace, empty values and "NULL" strings.
const FIELDS = [
    'position'=>'c.ORDINAL_POSITION', 'type'=>'c.COLUMN_TYPE', 'nullable'=>'c.IS_NULLABLE',
    'default'=>'c.COLUMN_DEFAULT', 'charset'=>'c.CHARACTER_SET_NAME', 'collation'=>'c.COLLATION_NAME',
    'char_length'=>'c.CHARACTER_MAXIMUM_LENGTH', 'octets'=>'c.CHARACTER_OCTET_LENGTH',
    'precision'=>'c.NUMERIC_PRECISION', 'scale'=>'c.NUMERIC_SCALE', 'time_precision'=>'c.DATETIME_PRECISION',
    'key'=>'c.COLUMN_KEY', 'extra'=>'c.EXTRA', 'expression'=>'c.GENERATION_EXPRESSION',
    'comment'=>'c.COLUMN_COMMENT', 'engine'=>'t.ENGINE', 'table_collation'=>'t.TABLE_COLLATION',
    'row_format'=>'t.ROW_FORMAT',
];

function columnMetadataQuery(string $target): string
{
    targetGuard($target);
    $fields=implode(",\n  ",array_map(fn($expr)=>"COALESCE(HEX(CAST($expr AS BINARY)), '-')",FIELDS));
    $source=SOURCE_DB;
    return <<<SQL
SELECT 'META', IF(c.TABLE_SCHEMA='$source','S','R'), c.TABLE_NAME, c.COLUMN_NAME,
  $fields
FROM information_schema.COLUMNS AS c
INNER JOIN information_schema.TABLES AS t
 ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
WHERE c.TABLE_SCHEMA IN ('$source','$target')
ORDER BY c.TABLE_SCHEMA,c.TABLE_NAME,c.ORDINAL_POSITION;
SQL;
}

function parseColumnRows(array $lines,array $tables): array
{
    $pairs=[];
    foreach ($lines as $line) {
        $cells=explode("\t",$line);
        ensure(count($cells)===4+count(FIELDS) && $cells[0]==='META','Incomplete column details.');
        [, $side, $table, $column]=$cells;
        ensure(in_array($side,['S','R'],true) && isset($tables[$table])
            && (bool)preg_match('/^[a-z_][a-z0-9_]{0,63}$/iD',$column) && !isset($pairs[$table][$side][$column]),
            'Unexpected or duplicate column metadata.');
        $values=array_slice($cells,4);
        foreach ($values as $value) ensure($value==='-' || $value==='' ||
            (strlen($value)%2===0 && ctype_xdigit($value)), 'Invalid metadata value.');
        $pairs[$table][$side][$column]=array_combine(array_keys(FIELDS),$values);
    }
    foreach ($tables as $table=>$meta) {
        ensure(isset($pairs[$table]['S'],$pairs[$table]['R'])
            && array_keys($pairs[$table]['S'])===$meta['columns'],
            "Incomplete metadata or source structure changed for $table. Stop writes and check the database.");
    }
    return $pairs;
}

// MySQL may print a redundant explicit text column character set/collation after a round trip.
// Remove only these clauses at the start of a genuine text column in mysql --batch output.
// The table default, attributes, quoted defaults, comments, expressions, keys and constraints stay intact.
// Only used AFTER confirming that all resolved column metadata, including collation, is identical.
function textForm(string $ddl): string
{
    $pattern='~((?<!\x5c)\x5cn +\x60[a-z_][a-z0-9_]*\x60 +(?:(?:var)?char\([0-9]+\)|(?:tiny|medium|long)?text))'.
        '(?: CHARACTER SET [a-z0-9_]+(?: COLLATE [a-z0-9_]+)?| COLLATE [a-z0-9_]+)(?=[ ,\x5c])~i';
    $value=preg_replace($pattern,'$1',$ddl);
    ensure($value!==null,'Unable to compare the text-column declarations.');
    return $value;
}

function ddlDifference(string $a, string $b): string
{
    $left=explode('\n',$a);
    $right=explode('\n',$b);
    foreach ($left as $i=>$line) {
        $other=$right[$i] ?? '';
        if ($line===$other) continue;
        if (preg_match('/^ +\x60([a-z_][a-z0-9_]*)\x60 /i',$line,$m)) return 'column_definition:'.$m[1];
        if (str_starts_with($line,') ENGINE=')) {
            $removeCounter=fn($s)=>preg_replace('/^(\) ENGINE=InnoDB) AUTO_INCREMENT=\d+ /','$1 ',$s);
            return $removeCounter($line)===$removeCounter($other) ? 'auto_increment_counter' : 'table_options';
        }
        if (str_contains($line,'CONSTRAINT ')) return 'constraint';
        if (str_contains($line,'KEY ')) return 'index';
        break;
    }
    return 'other_ddl';
}

function compareSchema(string $lhs,string $rhs,array $pair): array
{
    $s=$pair['S'];
    $r=$pair['R'];
    if (array_keys($s)!==array_keys($r)) return [false,'column_names_or_order'];
    foreach ($s as $column=>$values) {
        foreach ($values as $field=>$value) {
            if ($value!==$r[$column][$field]) return [false,"metadata:$column:$field"];
        }
    }
    if ($lhs===$rhs) return [true,'exact'];
    $a=textForm($lhs);
    $b=textForm($rhs);
    if ($a===$b) return [true,'equivalent_text_declaration'];
    return [false,ddlDifference($a,$b)];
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
    $put(columnMetadataQuery($target)."\n");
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
    $rowStart=0;
    while (isset($lines[$rowStart]) && str_starts_with($lines[$rowStart],"META\t")) ++$rowStart;
    $columns=parseColumnRows(array_splice($lines,0,$rowStart),$tables);
    ensure(count($lines)===3*count($tables),'Incomplete comparison results.');
    $dataOK=true;
    $schemaOK=true;
    $equivalent=0;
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
        [$schema,$reason]=compareSchema($sourceDdl,$destDdl,$columns[$table]);
        $data=$v[2]===$v[3] && $v[4]==='0';
        $dataOK=$dataOK && $data;
        $schemaOK=$schemaOK && $schema;
        if ($reason==='equivalent_text_declaration') ++$equivalent;
        $match=$schema && $data;
        $ok=$ok && $match;
        $sum+=(int)$v[2];
        $rows[]=[$table,$v[2],$v[3],$v[4],$schema?'YES':'NO',$match?'PASS':'FAIL',
            $data?'YES':'NO',$sourceDdl===$destDdl?'YES':'NO',$reason];
    }
    return ['rows'=>$rows,'total'=>$sum,'ok'=>$ok,'dataOK'=>$dataOK,'schemaOK'=>$schemaOK,'equivalent'=>$equivalent];
}


// Native clients prompt directly on the Windows console. No password is handled by PHP.
function client(array $cmd, ?string $input=null, ?string $cwd=null): string
{
    $fds=[0=>$input===null ? STDIN : ['file',$input,'rb'], 1=>['pipe','w'], 2=>STDERR];
    $process=proc_open($cmd,$fds,$pipes,$cwd,null,['bypass_shell'=>true]);
    ensure(is_resource($process),'Cannot start the MySQL client.');
    $out=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code=proc_close($process);
    ensure($code===0 && is_string($out),'MySQL client failed. Check the preceding local message.');
    return $out;
}
function tools(): array
{
    ensure(PHP_VERSION_ID>=80300 && PHP_OS_FAMILY==='Windows','Use Windows PowerShell with PHP 8.3 or newer.');
    ensure(function_exists('proc_open') && function_exists('hash_file') && function_exists('ctype_digit'),
        'Enable PHP CLI proc_open, hash and ctype.');
    $dirs=[getenv('DMEAS_MYSQL_BIN')];
    foreach (['ProgramW6432','ProgramFiles'] as $key) {
        $root=getenv($key);
        if ($root) $dirs[]=$root.'\MySQL\MySQL Server 8.4\bin';
    }
    $bin=null;
    foreach (array_unique(array_filter($dirs)) as $dir) {
        if (is_file($dir.'\mysql.exe') && is_file($dir.'\mysqldump.exe')) {
            $bin=realpath($dir);
            break;
        }
    }
    ensure(is_string($bin),'Set DMEAS_MYSQL_BIN to the installed MySQL Server 8.4 bin directory. See START-HERE.txt.');
    $common=['--no-defaults','--no-login-paths','--protocol=TCP','--host=127.0.0.1','--port=3306',
        '--user=root','--password','--default-character-set=utf8mb4'];
    foreach (['mysql','mysqldump'] as $name) {
        $path=$bin.'\\'.$name.'.exe';
        $ver=client([$path,'--no-defaults','--no-login-paths','--version']);
        ensure((bool)preg_match('/\b8\.4\.\d+\b/',$ver) && stripos($ver,'mariadb')===false,
            "Expected MySQL 8.4 $name.");
        echo trim($ver).PHP_EOL;
    }
    $mysql=[$bin.'\mysql.exe',...$common,'--batch','--skip-column-names','--skip-reconnect','--local-infile=0'];
    $dump=[$bin.'\mysqldump.exe',...$common,'--single-transaction','--quick','--no-tablespaces',
        '--set-gtid-purged=OFF','--skip-triggers','--skip-comments','--skip-add-drop-table',
        '--skip-add-locks','--skip-disable-keys','--skip-lock-tables','--skip-extended-insert',
        '--complete-insert','--hex-blob','--result-file=unfinished.sql',SOURCE_DB];
    return [$mysql,$dump];
}
function writeFileChecked(string $file, string $body): void
{
    ensure(file_put_contents($file,$body)===strlen($body),'Unable to save local evidence.');
}
function runDrill(string $mode): void
{
    ensure(in_array($mode,['--check','--run'],true),'Pass --check first or --run for a local demo drill.');
    [$mysql,$dump]=tools();
    $local=realpath((string)getenv('LOCALAPPDATA'));
    ensure(getenv('LOCALAPPDATA') && $local && is_dir($local) && is_writable($local),'LOCALAPPDATA needs to be writable.');
    $base=$local.'\DMEAS-Recovery';
    echo "Preflight OK | Step 50B v2 | local MySQL 8.4 tools | 127.0.0.1:3306 | dmeas_db".PHP_EOL;
    if ($mode==='--check') {
        echo 'No database connection or backup was attempted.'.PHP_EOL;
        return;
    }
    $target='dmeas_drill_'.bin2hex(random_bytes(12));
    targetGuard($target);
    echo "Local demo only. The app and scheduler should be paused.".PHP_EOL;
    echo "[1/3] Check source structure. Enter local MySQL root password in this console.".PHP_EOL;
    $info=readStructure(client([...$mysql,'--execute='.metadataQuery()]));
    echo count($info['tables'])." InnoDB tables with primary keys.".PHP_EOL;
    $stamp=gmdate('Ymd-His');
    $dir=$base.'\\'.$stamp.'-'.substr($target,-8);
    ensure(!file_exists($dir) && mkdir($dir,0700,true),'Unable to make a new private run directory.');
    echo 'Private run directory: '.$dir.PHP_EOL;
    $partial=$dir.'\unfinished.sql';
    $backup=$dir.'\backup.sql';
    $scratch=$dir.'\temporary-input.sql';
    echo '[2/3] Export dmeas_db. Enter local MySQL root password.'.PHP_EOL;
    $start=hrtime(true);
    client($dump,null,$dir);
    $export=round((hrtime(true)-$start)/1e9,2);
    ensure(is_file($partial) && filesize($partial)>0,'No SQL dump created.');
    inspectBackup($partial,$info['tables']);
    ensure(!file_exists($backup) && rename($partial,$backup),'Cannot finalize the new dump.');
    $hash=hash_file('sha256',$backup);
    ensure(is_string($hash),'Unable to read backup for checksum.');
    writeFileChecked($dir.'\backup.sha256',$hash."  backup.sql\r\n");
    echo "Backup written and checked. Restore target: $target".PHP_EOL;
    $started=false;
    try {
        $handle=fopen($scratch,'xb');
        ensure(is_resource($handle),'Unable to create scratch input.');
        try {
            $src=fopen($backup,'rb');
            ensure(is_resource($src),'Unable to open the new SQL dump.');
            try { writeRestore($handle,$src,$target,$info); }
            finally { fclose($src); }
        } finally { fclose($handle); }
        ensure($hash===hash_file('sha256',$backup),'New backup changed. Restore cancelled.');
        echo '[3/3] Restore to a new scratch schema, compare and remove only that schema.'.PHP_EOL;
        echo 'Enter local MySQL root password.'.PHP_EOL;
        $start=hrtime(true);
        $started=true;
        $out=client([...$mysql,'--binary-mode'],$scratch,$dir);
        $restore=round((hrtime(true)-$start)/1e9,2);
        $started=false;
        $result=evaluate($out,$info['tables'],$target);
    } finally {
        if (is_file($scratch) && !unlink($scratch)) echo "Remove the temporary-input.sql copy privately.".PHP_EOL;
        if ($started) echo "If this session stopped mid-restore, inspect only $target in Workbench. Do not reuse it.".PHP_EOL;
    }
    $csv="table_name,source_rows,restored_rows,different_or_missing,schema_equal,result,data_equal,ddl_text_equal,schema_detail\r\n";
    foreach ($result['rows'] as $row) {
        $csv.=implode(',',$row)."\r\n";
        if ($row[5]==='FAIL') {
            echo 'Mismatch in '.$row[0].' | Data: '.$row[6].' | Schema: '.$row[4].' | '.$row[8].PHP_EOL;
        }
    }
    writeFileChecked($dir.'\tables.csv',$csv);
    $status=$result['ok']?'PASS':'FAIL';
    $details=[
        'Data comparison: '.($result['dataOK']?'PASS':'FAIL'),
        'Schema comparison: '.($result['schemaOK']?'PASS':'FAIL'),
        'Equivalent text declarations (tables): '.$result['equivalent'],
    ];
    $summary=implode("\r\n",[
        'DMEAS | Step 50B v2 | Local database restore drill',
        'Completed UTC: '.gmdate('Y-m-d H:i:s'),
        'Server: MySQL '.$info['version'].' | Source: '.SOURCE_DB,
        'Temporary schema: '.$target.' | Removed: YES',
        'Table definitions compared: '.count($result['rows']),
        'Source rows checked: '.$result['total'],
        'Dump bytes: '.filesize($backup),
        'Backup SHA-256: '.$hash,
        'Export elapsed (s, includes password entry): '.$export,
        'Restore, compare and cleanup elapsed (s, includes password entry): '.$restore,
        ...$details,
        'Scope: InnoDB, table definitions, effective column settings, counts, primary keys and binary values.',
        'Text declarations count as equivalent only if all checked metadata and the rest of the DDL match.',
        'Excludes external uploads, keys, accounts/grants and service recovery.',
        'Result: '.$status,'',
    ]);
    writeFileChecked($dir.'\summary.txt',$summary);
    echo "Tables: ".count($result['rows'])." | Rows checked: ".$result['total']." | Scratch removed: YES".PHP_EOL;
    foreach ($details as $detail) echo $detail.PHP_EOL;
    echo 'Result: '.$status.PHP_EOL;
    ensure($result['ok'],'See schema_detail and data_equal in tables.csv. Do not modify the source to make a test pass.');
}
try {
    runDrill($argc===2 ? $argv[1] : '');
} catch(Throwable $e) {
    fwrite(STDERR,'Stopped. '.$e->getMessage().PHP_EOL);
    exit(1);
}
