<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
function stopInstall(string $reason): never {
    fwrite(STDERR,"Stopped. $reason\n");
    exit(1);
}
function readQueueFile(string $path): string {
    if (!is_file($path) || is_link($path) || ($s = @file_get_contents($path)) === false) {
        stopInstall("Cannot safely read $path.");
    }
    return str_replace("\r\n","\n",$s);
}
if ($argc > 2 || ($argc === 2 && $argv[1] !== '--apply')) stopInstall('Use --apply or no arguments.');
$apply = $argc === 2;
foreach (['artisan','bootstrap/app.php','routes/console.php','vendor/autoload.php','phpunit.reporting.xml'] as $p) {
    if (!is_file($p)) stopInstall('Run in the existing Laravel web directory. Missing '.$p);
}
if (realpath(getcwd())===realpath(__DIR__.'/web')) stopInstall('Run from your project web directory.');
$jobs='database/migrations/2026_12_28_000033_create_jobs_table.php';
$failed='database/migrations/2026_12_28_000034_create_failed_jobs_table.php';
$targets=[
    $jobs=>'jobs', $failed=>'failed_jobs',
    'app/Jobs/DmeasQueueProbe.php'=>null,
    'app/Console/Commands/DmeasQueueCheck.php'=>null,
    'tests/Feature/QueueReadinessTest.php'=>null,
];
foreach (['database','database/migrations','app','app/Console','app/Console/Commands','tests','tests/Feature'] as $dir) {
    if (!is_dir($dir) || is_link($dir)) stopInstall("Check the project directory $dir.");
}
if (is_link('app/Jobs') || (file_exists('app/Jobs') && !is_dir('app/Jobs'))) stopInstall('Check app/Jobs.');
$other=[];
foreach (glob('database/migrations/*.php') ?: [] as $file) {
    $file=str_replace('\\','/',$file);
    if (array_key_exists($file,$targets)) continue;
    $text=readQueueFile($file);
    foreach (['jobs','failed_jobs'] as $table) {
        $ddl = '~(?:\b(?:Schema\s*::|->)\s*create\s*\(\s*["\']'.$table.'["\']|\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[\x60"\[]?'.$table.'[\x60"\]]?\s*\()~i';
        if (preg_match($ddl,$text)) $other[$table][]=$file;
    }
}
$todo=[];
foreach ($targets as $file=>$table) {
    $s=readQueueFile(__DIR__.'/web/'.$file);
    if (is_link($file)) stopInstall("Refusing symlink at $file.");
    if ($table && isset($other[$table])) {
        if (file_exists($file) || count($other[$table])!==1) stopInstall("Multiple migrations detected for $table. Review before applying.");
        echo 'KEEP   '.$other[$table][0].' already defines '.$table.". Check that it has run.\n";
        continue;
    }
    if (file_exists($file)) {
        if (readQueueFile($file)!==$s) stopInstall("Conflict in $file. No project files were written.");
        echo "SAME   $file\n";
    } else {
        $todo[$file]=$s;
        echo "ADD    $file\n";
    }
}
if (!$apply) { echo "Preview only. Use --apply to install.\n"; exit(0); }
$created=[]; $made=false;
try {
    if (!is_dir('app/Jobs')) {
        if (!mkdir('app/Jobs',0755)) throw new RuntimeException('Cannot create app/Jobs.');
        $made=true;
    }
    foreach ($todo as $file=>$s) {
        $out=@fopen($file,'xb');
        if (!$out) throw new RuntimeException("Cannot create $file.");
        $created[]=$file;
        try {
            if (fwrite($out,$s)!==strlen($s) || !fflush($out)) throw new RuntimeException("Write failed in $file.");
        } finally { fclose($out); }
    }
    echo count($created)." file(s) added. No existing files, .env or database settings changed.\n";
} catch (Throwable $e) {
    foreach (array_reverse($created) as $file) if (!@unlink($file)) echo "Review partial file $file\n";
    if ($made) @rmdir('app/Jobs');
    stopInstall($e->getMessage());
}
