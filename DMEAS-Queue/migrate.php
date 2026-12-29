<?php
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\{DB, Schema};
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Question\Question;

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
function sameQueueMigration(string $file): bool {
    $installed = @file_get_contents($file);
    $source = @file_get_contents(__DIR__.'/web/'.$file);
    return is_string($installed) && is_string($source) && strlen($source)>200 &&
        str_replace("\r\n","\n",$source) === str_replace("\r\n","\n",$installed);
}
if ($argc !== 1 || !is_file('artisan') || !is_file('bootstrap/app.php') || !is_file('vendor/autoload.php')) {
    stopQueueMigration('Run php ..\DMEAS-Queue\migrate.php from web.');
}
if (!extension_loaded('pdo_mysql')) stopQueueMigration('CLI PHP needs pdo_mysql.');
if (is_file('bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE') !== false) {
    stopQueueMigration('Check APP_CONFIG_CACHE and run php artisan config:clear first.');
}
$files = [
    'jobs'=>'2026_12_28_000033_create_jobs_table',
    'failed_jobs'=>'2026_12_28_000034_create_failed_jobs_table',
];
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
    $stage='hidden password prompt';
    $helper = new QuestionHelper();
    $question=(new Question("Enter the local dmeas_migrator password (hidden): "))
        ->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
    $password=$helper->ask(new ArgvInput(),new ConsoleOutput(),$question);
    if (!is_string($password) || $password==='') stopQueueMigration('No password entered.');
    $stage='migration account';
    DB::purge('mysql');
    config(['database.connections.mysql.username'=>'dmeas_migrator','database.connections.mysql.password'=>$password]);
    unset($password);
    checkIdentity('dmeas_migrator');
    $stage='migration history';
    if (!Schema::hasTable('migrations') || !DB::table('migrations')->exists()) stopQueueMigration('Expected the existing DMEAS migration history.');
    $paths=[];
    foreach ($files as $table=>$name) {
        $file="database/migrations/$name.php";
        $present=Schema::hasTable($table);
        $logged=DB::table('migrations')->where('migration',$name)->exists();
        if (is_link($file) || (file_exists($file) && !sameQueueMigration($file))) stopQueueMigration("Review $file before continuing.");
        if ($present) {
            if (!$logged && is_file($file)) stopQueueMigration("Existing $table table has no matching migration entry. Review its origin. Keep the table.");
            echo "KEEP   $table already exists.\n";
            continue;
        }
        if ($logged || !is_file($file)) stopQueueMigration("Missing table $table. Inspect the installed migrations and their status. No unrelated migration will be run.");
        $paths[]=$file;
    }
    if (!$paths) { echo "Both tables present. No migrations required.\n"; exit(0); }
    $stage='queue SQL preview';
    $args=['--path'=>$paths,'--no-interaction'=>true];
    if ($kernel->call('migrate',$args+['--pretend'=>true])!==0) stopQueueMigration('Preview failed. Check the migration account.');
    $sql=$kernel->output();
    if (preg_match_all('/\bCREATE\s+TABLE\s+(?:jobs|failed_jobs)\s*\(/i',$sql)!==count($paths)
        || preg_match('/\b(?:DROP|DELETE|ALTER|TRUNCATE)\b/i',$sql)) stopQueueMigration('Unexpected preview. Review the queue migrations.');
    echo $sql."\nOnly continue for the local demo and the expected queue tables.\n";
    echo "Type YES to create the listed table(s). Press Enter to cancel: ";
    if (trim((string)fgets(STDIN))!=='YES') { echo "Preview only. No migration applied.\n"; exit(0); }
    foreach ($paths as $file) {
        if (is_link($file) || !sameQueueMigration($file)) stopQueueMigration("Review changed file $file.");
    }
    $stage='applying queue migrations';
    if ($kernel->call('migrate',$args)!==0) stopQueueMigration('Migration did not complete. Check status before retrying.');
    foreach ($files as $table=>$name) {
        if (!Schema::hasTable($table) || (in_array("database/migrations/$name.php",$paths,true) && !DB::table('migrations')->where('migration',$name)->exists())) {
            stopQueueMigration('Review migration status. No automatic rollback was attempted.');
        }
    }
    echo "OK | jobs and failed_jobs present. Next, review setup/grants.sql in MySQL Workbench.\n";
} catch (Throwable $e) {
    $n = ($e instanceof PDOException) ? (int)($e->errorInfo[1]??0) : 0;
    stopQueueMigration("Check $stage".($n?" (MySQL $n)":"").". Check migration status before retrying. No automatic rollback.");
}
