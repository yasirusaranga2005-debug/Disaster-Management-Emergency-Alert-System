<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB, Schema};

// Separate local CLI process. Migrator credentials are never saved to .env.
if (PHP_SAPI !== 'cli') exit(1);
function stopQueueMigration(string $message): never {
    fwrite(STDERR, "Stopped. $message\n");
    exit(1);
}
function checkIdentity(string $account): void {
    $row = DB::selectOne('SELECT CURRENT_USER() AS acct, DATABASE() AS db_name');
    if ($row->acct !== $account.'@localhost' || $row->db_name !== 'dmeas_db') {
        stopQueueMigration('Unexpected MySQL identity. Check local settings.');
    }
    echo $row->acct." / dmeas_db\n";
}
const JOB_MIGRATION = '0001_01_01_000002_create_jobs_table';
const QUEUE_TABLES = ['jobs','job_batches','failed_jobs'];

function inspectQueuePlan(array $queries): array {
    $creates=[];
    $need=['migrations'=>['SELECT','INSERT']];
    foreach ($queries as $q) {
        $query=strtolower(trim(str_replace(chr(96),'',$q)));
        if (preg_match('/;|\b(drop|truncate|delete|rename|replace|insert|update|modify|change|as\s+select)\b/',$query)) {
            stopQueueMigration('Unexpected SQL in migration preview. No migration applied.');
        }
        if (preg_match('/^create\s+table\s+(jobs|job_batches|failed_jobs)\s*\(/',$query,$m)) {
            if (isset($creates[$m[1]])) stopQueueMigration('Duplicate CREATE TABLE.');
            $creates[$m[1]]=true;
            $need[$m[1]]=['CREATE'];
        } elseif (preg_match('/^alter\s+table\s+(jobs|job_batches|failed_jobs)\s+add\s+(?:primary\s+key|unique(?:\s+(?:index|key))?|index|key)\b/',$query,$m)
            && isset($creates[$m[1]])) {
            $need[$m[1]]=['CREATE','ALTER','INSERT'];
        } else {
            stopQueueMigration('Review the existing migration. Only CREATE TABLE and queue indexes are expected.');
        }
    }
    if (array_diff(QUEUE_TABLES,array_keys($creates))) stopQueueMigration('Expected CREATE TABLE for jobs, job_batches and failed_jobs.');
    return $need;
}

// Inspect direct local grants without printing unrelated grants or account details.
function queueMissingRights(array $need,array $grants): array {
    foreach ($grants as $line) {
        $grant=strtoupper(str_replace([chr(96),'\\_'],['','_'],$line));
        if (!preg_match('/^GRANT\s+(.+?)\s+ON\s+(\*|DMEAS_DB)\.(\*|MIGRATIONS|JOBS|JOB_BATCHES|FAILED_JOBS)\s+TO\s+/',$grant,$m)) continue;
        $given=array_map('trim',explode(',',$m[1]));
        foreach (array_keys($need) as $table) {
            if ($m[3] !== '*' && $m[3] !== strtoupper($table)) continue;
            $need[$table] = in_array('ALL PRIVILEGES',$given,true) ? [] : array_values(array_diff($need[$table],$given));
        }
    }
    return array_filter($need);
}
function queuePlan($kernel,string $file): array {
    $queries=[];
    DB::connection()->beforeExecuting(static function($sql,$params,$connection) use (&$queries) {
        if ($connection->pretending()) $queries[]=$sql;
    });
    if ($kernel->call('migrate',['--path'=>[$file],'--pretend'=>true,'--no-interaction'=>true])!==0) {
        stopQueueMigration('SQL preview failed. Check the migration and connection.');
    }
    $kernel->output();
    return $queries;
}

// Windows PowerShell 5.1 supplies its own Get-Credential dialog.
// A private child pipe passes the one entered value back to this local PHP
// process. Never put it in a command line, environment variable or file.
function promptLocalMigrator(): string {
    if (PHP_OS_FAMILY !== 'Windows' || !function_exists('proc_open')) {
        stopQueueMigration('Windows PowerShell and PHP proc_open are required for the account dialog.');
    }
    $windows = getenv('SystemRoot') ?: 'C:\\Windows';
    $ps = $windows.'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($ps)) stopQueueMigration('Windows PowerShell 5.1 not found.');
    $command = <<<'PS'
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try {
    $credential = Microsoft.PowerShell.Security\Get-Credential -UserName 'dmeas_migrator' -Message 'DMEAS local MySQL migration - dmeas_db. Use the dmeas_migrator password only. Cancel to stop.'
    if ($null -eq $credential -or $credential.UserName -cne 'dmeas_migrator' -or $credential.Password.Length -lt 1) { exit 2 }
    $bytes = [Text.Encoding]::UTF8.GetBytes($credential.GetNetworkCredential().Password)
    try {
        $pipe = [Console]::OpenStandardOutput()
        $size = [BitConverter]::GetBytes([int]$bytes.Length)
        $pipe.Write($size,0,$size.Length)
        $pipe.Write($bytes,0,$bytes.Length)
        $pipe.Flush()
    } finally {
        [Array]::Clear($bytes,0,$bytes.Length)
        $credential.Password.Dispose()
    }
} catch { exit 3 }
exit 0
PS;
    echo "Windows credential dialog | User: dmeas_migrator | Cancel to stop\n";
    $p = @proc_open([$ps,'-NoLogo','-NoProfile','-STA','-Command',$command],[
        0=>['file','NUL','r'], 1=>['pipe','w'], 2=>['file','NUL','a'],
    ],$pipes,null,null,['bypass_shell'=>true]);
    if (!is_resource($p)) stopQueueMigration('Could not start Windows PowerShell.');
    $packet = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($p);
    if ($code!==0 || !is_string($packet) || strlen($packet)<5) {
        stopQueueMigration('Credential dialog cancelled or unavailable. No migrator login attempted.');
    }
    $length = unpack('Vn',substr($packet,0,4))['n'];
    if ($length!==strlen($packet)-4 || $length>4096) {
        stopQueueMigration('Unexpected dialog output. No migrator login attempted.');
    }
    $pass = substr($packet,4);
    if (strpbrk($pass,"\r\n\0")!==false) stopQueueMigration('Unexpected line break. No migrator login attempted.');
    return $pass;
}

$onlyCheck=($argc===2 && $argv[1]==='--check');
if ((!$onlyCheck && $argc !== 1) || !is_file('artisan') || !is_file('bootstrap/app.php') || !is_file('vendor/autoload.php')) {
    stopQueueMigration('Run php ..\DMEAS-Queue-Setup-v2.php from web.');
}
if (!extension_loaded('pdo_mysql')) stopQueueMigration('CLI PHP needs pdo_mysql.');
if (is_file('bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE') !== false) {
    stopQueueMigration('Check APP_CONFIG_CACHE and run php artisan config:clear first.');
}

$file='database/migrations/'.JOB_MIGRATION.'.php';
if (is_link($file) || !is_file($file) || !is_readable($file)) stopQueueMigration("Missing or linked $file.");
$before=file_get_contents($file);
if (!is_string($before) || $before==='') stopQueueMigration('Cannot read migration.');
$stage='bootstrap';
try {
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $kernel=$app->make(Kernel::class);
    $kernel->bootstrap();
    $db = config('database.connections.mysql');
    if ($app->configurationIsCached() || !$app->environment('local') ||
        config('database.default') !== 'mysql' || ($db['driver']??'')!=='mysql' ||
        !in_array($db['host']??'', ['localhost','127.0.0.1'],true) || (int)($db['port']??0)!==3306 ||
        ($db['username']??'')!=='dmeas_app' || ($db['database']??'')!=='dmeas_db' ||
        !empty($db['unix_socket']) || !empty($db['prefix']) || !empty($db['url']) || !empty($db['read']) || !empty($db['write']) ||
        config('database.migrations.table')!=='migrations') {
        stopQueueMigration('Use local dmeas_db on port 3306 with the regular dmeas_app configuration.');
    }
    $stage='application account';
    checkIdentity('dmeas_app');
    $stage='Windows credential dialog';
    $password=promptLocalMigrator();
    $stage='migration account';
    DB::purge('mysql');
    config(['database.connections.mysql.username'=>'dmeas_migrator','database.connections.mysql.password'=>$password]);
    unset($password);
    checkIdentity('dmeas_migrator');
    if ($onlyCheck) {
        echo "Login OK | No migrations applied.\n";
        exit(0);
    }
    Schema::clearResolvedInstance('db.schema');
    $stage='migration history';
    $schema=DB::connection()->getSchemaBuilder();
    if (!$schema->hasTable('migrations') || !DB::table('migrations')->exists()) stopQueueMigration('Expected the existing DMEAS migration history.');
    $logged=DB::table('migrations')->where('migration',JOB_MIGRATION)->exists();
    $present=array_values(array_filter(QUEUE_TABLES,fn($table)=>$schema->hasTable($table)));
    if ($logged && count($present)===3) {
        echo "OK | Migration recorded | jobs, job_batches, failed_jobs present | No changes.\n";
        exit(0);
    }
    if ($logged || $present) {
        echo 'Visible queue tables: '.(implode(', ',$present)?:'none')."\n";
        stopQueueMigration('Table state and migration history need review. No changes. Preserve existing data.');
    }
    $stage='SQL preview';
    $plan=queuePlan($kernel,$file);
    $required=inspectQueuePlan($plan);
    echo "Preview | $file\n";
    foreach ($plan as $q) echo $q.";\n";
    $stage='migration permission check';
    $grants=array_map(static fn($row)=>(string)array_values((array)$row)[0],DB::select('SHOW GRANTS'));
    $missing=queueMissingRights($required,$grants);
    if ($missing) {
        foreach($missing as $table=>$rights) echo "Direct grant not confirmed | $table | ".implode(', ',$rights)."\n";
        stopQueueMigration('Check local dmeas_migrator rights with the administrator. Role-based grants may need separate review. No migration applied.');
    }
    echo "Local demo only. Type YES to run this one migration. Enter cancels: ";
    if (trim((string)fgets(STDIN))!=='YES') { echo "Preview only. No migration applied.\n"; exit(0); }
    if (is_link($file) || $before!==file_get_contents($file)) stopQueueMigration('Migration file changed after preview.');
    foreach (QUEUE_TABLES as $table) if ($schema->hasTable($table)) stopQueueMigration("Table $table appeared after preview. Review its origin.");
    $stage='applying the jobs migration';
    $next=0;
    DB::connection()->beforeExecuting(static function($sql) use (&$next,$plan) {
        if (preg_match('/^\s*(?:select|show)\b/i',$sql)) return;
        if (isset($plan[$next]) && $sql===$plan[$next]) { $next++; return; }
        if ($next===count($plan) && preg_match('/^insert into migrations\s*\(/i',str_replace([chr(96),chr(34)],'',$sql))) return;
        throw new RuntimeException('Unexpected query during queue setup.');
    });
    if ($kernel->call('migrate',['--path'=>[$file],'--no-interaction'=>true])!==0) stopQueueMigration('Check migration status before retrying.');
    if (!DB::table('migrations')->where('migration',JOB_MIGRATION)->exists()) stopQueueMigration('Missing migration record. Review before retrying.');
    foreach (QUEUE_TABLES as $table) if (!$schema->hasTable($table)) stopQueueMigration("Missing $table. Review before retrying.");
    echo "OK | Migration recorded | jobs, job_batches, failed_jobs present\n";
    echo "Next: use the existing DMEAS-Queue/setup/grants.sql in local MySQL Workbench.\n";
} catch (Throwable $e) {
    $n = ($e instanceof PDOException) ? (int)($e->errorInfo[1]??0) : 0;
    if ($stage==='migration account' && $n===1045) {
        stopQueueMigration('MySQL 1045. Migrator login rejected before any queue changes. Stop retrying. Check the local account and saved password in MySQL Workbench.');
    }
    stopQueueMigration("Check $stage".($n?" (MySQL $n)":"").". Check migration status before retrying. No automatic rollback.");
}
