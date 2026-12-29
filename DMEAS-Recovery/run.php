<?php
declare(strict_types=1);
namespace Dmeas\Recovery;

use Throwable;
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/Recovery.php';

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
    echo "Preflight OK | local MySQL 8.4 tools | 127.0.0.1:3306 | dmeas_db".PHP_EOL;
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
    $csv="table_name,source_rows,restored_rows,different_or_missing,ddl_equal,result\r\n";
    foreach ($result['rows'] as $row) {
        $csv.=implode(',',$row)."\r\n";
        if ($row[5]==='FAIL') echo 'Mismatch in '.$row[0].PHP_EOL;
    }
    writeFileChecked($dir.'\tables.csv',$csv);
    $status=$result['ok']?'PASS':'FAIL';
    $summary=implode("\r\n",[
        'DMEAS | Step 50B | Local database restore drill',
        'Completed UTC: '.gmdate('Y-m-d H:i:s'),
        'Server: MySQL '.$info['version'].' | Source: '.SOURCE_DB,
        'Temporary schema: '.$target.' | Removed: YES',
        'Table definitions compared: '.count($result['rows']),
        'Source rows checked: '.$result['total'],
        'Dump bytes: '.filesize($backup),
        'Backup SHA-256: '.$hash,
        'Export elapsed (s, includes password entry): '.$export,
        'Restore, compare and cleanup elapsed (s, includes password entry): '.$restore,
        'Scope: InnoDB tables, SHOW CREATE TABLE, counts, primary keys and null-safe binary value comparisons.',
        'Excludes external uploads, keys, accounts/grants and service recovery.',
        'Result: '.$status,'',
    ]);
    writeFileChecked($dir.'\summary.txt',$summary);
    echo "Tables: ".count($result['rows'])." | Rows checked: ".$result['total']." | Scratch removed: YES".PHP_EOL;
    echo 'Result: '.$status.PHP_EOL;
    ensure($result['ok'],'Review tables.csv. Pause all demo writes before retrying in a new run.');
}
try {
    runDrill($argc===2 ? $argv[1] : '');
} catch(Throwable $e) {
    fwrite(STDERR,'Stopped. '.$e->getMessage().PHP_EOL);
    exit(1);
}
