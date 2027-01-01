<?php
declare(strict_types=1);

// Run in DMEAS web/. The test files and evidence stay outside the app.
if (PHP_SAPI !== 'cli') exit(1);
function stop50C(string $reason): never {
    fwrite(STDERR, "STOP | ".$reason.PHP_EOL);
    exit(1);
}
if ($argc>2 || ($argc===2 && $argv[1]!=='--check')) stop50C('Use --check or no arguments.');
$web=getcwd();
if (!$web || !is_file('artisan')) stop50C('Run from the Laravel web directory.');
if (str_starts_with(strtolower(__DIR__.DIRECTORY_SEPARATOR),strtolower($web.DIRECTORY_SEPARATOR))) {
    stop50C('Extract DMEAS-Access-50C outside web.');
}
foreach (['vendor/autoload.php','vendor/phpunit/phpunit/phpunit','phpunit.reporting.xml',
    'bootstrap/app.php','tests/TestCase.php','app/Services/PrivateLive.php','routes/dmeas-private-channel.php',
    'app/Services/ResponseTracking.php','routes/dmeas-live-summary.php','routes/my-profile.php','public/dmeas-nearby.css','public/chart.umd-4.5.1.min.js',
    'app/Services/ResourceManager.php','app/Services/DirectoryPlaces.php'] as $file) {
    if (!is_file($file)) stop50C("Missing $file. Use DMEAS with Directory, Charts, Nearby and Live updates installed.");
}
$test=__DIR__.'/CourseworkAccessTest.php';
if (!is_file($test) || !is_file(__DIR__.'/report.php')) stop50C('Extract all files from the archive.');
if (is_file('bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE')!==false) {
    stop50C('Check APP_CONFIG_CACHE. Run php artisan config:clear and repeat --check.');
}
if (is_file('bootstrap/cache/routes-v7.php') || getenv('APP_ROUTES_CACHE')!==false) {
    stop50C('Check APP_ROUTES_CACHE. Run php artisan route:clear and repeat --check.');
}
if (!extension_loaded('pdo_sqlite') || !function_exists('simplexml_load_file')) stop50C('Enable PDO SQLite and SimpleXML in CLI PHP.');
$xml=simplexml_load_file('phpunit.reporting.xml',SimpleXMLElement::class,LIBXML_NONET);
if (!$xml || $xml->getName()!=='phpunit' || (string)$xml['bootstrap']!=='vendor/autoload.php') {
    stop50C('Use the DMEAS phpunit.reporting.xml with vendor/autoload.php.');
}
$must=['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','DB_URL'=>'',
    'SESSION_DRIVER'=>'array','MAIL_MAILER'=>'array','CACHE_STORE'=>'array','QUEUE_CONNECTION'=>'sync'];
foreach ($must as $name=>$value) {
    $nodes=$xml->xpath("/phpunit/php/*[@name='$name']");
    if (count($nodes)!==1 || $nodes[0]->getName()!=='env' || (string)$nodes[0]['force']!=='true'
        || !isset($nodes[0]['value']) || (string)$nodes[0]['value']!==$value) {
        stop50C("Check forced setting $name in phpunit.reporting.xml. Do not change the application database.");
    }
}
echo "Preflight OK | testing | SQLite :memory: | array sessions, mail and cache | sync queue\n";
$hasOverview=str_contains((string)file_get_contents('app/Services/VerifiedAreas.php'),'function dashboardOverview(');
echo $hasOverview ? "Dashboard | updated overview detected\n" : "Dashboard | standard live summary detected\n";
if ($argc===2) {
    echo "Check only. No application boot or tests.\n";
    exit(0);
}
$dir=__DIR__.'/evidence-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
if (!mkdir($dir,0700)) stop50C('Extract to a writable folder.');
define('DMEAS_EVIDENCE_50C',$dir);
echo "Evidence folder: ".basename($dir)." (UTC)\n";
$fh=fopen($dir.'/access-matrix.csv','xb');
if (!$fh) stop50C('Cannot write evidence.');
fputcsv($fh,['Actor','Request','Expected HTTP','Observed HTTP','Result'],',','"','');
fclose($fh);
// Ephemeral process settings. Never change the application's APP_KEY or credentials.
foreach ($must+['APP_KEY'=>'base64:'.base64_encode(random_bytes(32)),'APP_DEBUG'=>'false','APP_URL'=>'http://127.0.0.1:8000',
    'DMEAS_PUSH_ENABLED'=>'false','DMEAS_LOCAL_OSRM'=>'false','BROADCAST_CONNECTION'=>'null',
    'LOG_CHANNEL'=>'null','DMEAS_LIVE_ENABLED'=>'false'] as $name=>$value) {
    putenv($name.'='.$value);
    $_SERVER[$name]=$_ENV[$name]=$value;
}
define('DMEAS_50C_OVERVIEW',$hasOverview);
function finish50C(string $dir, bool $hasOverview, int $exitCode): bool {
    $summary=$dir.'/summary.txt';
    $doc=@simplexml_load_file($dir.'/results.xml',SimpleXMLElement::class,LIBXML_NONET);
    $rows=@file($dir.'/access-matrix.csv',FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $n=$rows ? count($rows)-1 : 0;
    $bad=$rows ? count(array_filter($rows,static fn($line)=>str_ends_with($line,',FAIL'))) : 0;
    $cases=$doc ? $doc->xpath('//testcase') : [];
    $checks=0;
    $failed=0;
    foreach ($cases as $item) {
        $checks+=(int)$item['assertions'];
        if (isset($item->error)||isset($item->failure)||isset($item->skipped)) $failed++;
    }
    $unique=[];
    foreach (array_slice($rows ?: [],1) as $row) {
        $columns=str_getcsv($row,',','"','');
        if (count($columns)!==5 || $columns[4]!=='PASS' || $columns[2]!==$columns[3]) continue;
        $unique[$columns[0].'|'.$columns[1]]=true;
    }
    $done = count($unique)===243 && $exitCode===0 && count($cases)===34 && $n===243 && $bad===0 && $failed===0;
    $lines=['DMEAS | Step 50C | Access control','UTC '.gmdate('Y-m-d H:i:s'),
        'PHP '.PHP_VERSION.' | Laravel '.\Illuminate\Foundation\Application::VERSION.' | PHPUnit '.\PHPUnit\Runner\Version::id(),
        'Testing | SQLite in memory | synthetic data | simulated broadcasting',
        'Dashboard '.($hasOverview?'overview included':'counts only'),
        'Tests '.count($cases).' | Assertions '.$checks.' | Failed, errored or skipped '.$failed,
        'Access matrix '.$n.' responses | Mismatches '.$bad,
        'Result '.($done?'PASS':'CHECK RUN OUTPUT'),
        'Use alongside the PHPUnit exit result. A partial run is not a pass.'];
    if (file_put_contents($summary,implode(PHP_EOL,$lines).PHP_EOL)===false) stop50C('Cannot write summary.txt.');
    report50C($dir,$cases,$lines,$done,$checks,$bad,$n);
    echo implode(PHP_EOL,array_slice($lines,5,3)).PHP_EOL;
    echo "Open ".basename($dir)."/report.html for a printable summary.\n";
    return $done;
}
$_SERVER['argv']=['phpunit','-c','phpunit.reporting.xml','--colors=never','--do-not-cache-result',
    '--testdox','--testdox-text',$dir.'/checks.txt','--log-junit',$dir.'/results.xml',$test];
$_SERVER['argc']=count($_SERVER['argv']);
require __DIR__.'/report.php';
define('PHPUNIT_COMPOSER_INSTALL',$web.'/vendor/autoload.php');
require PHPUNIT_COMPOSER_INSTALL;
$exitCode = (new \PHPUnit\TextUI\Application)->run($_SERVER['argv']);
$complete = finish50C($dir,$hasOverview,$exitCode);
exit($complete?0:($exitCode?:1));

