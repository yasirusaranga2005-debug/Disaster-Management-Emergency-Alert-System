<?php
declare(strict_types=1);

// Start in the Laravel web directory. No copies, installer or MySQL connection required.
if (PHP_SAPI !== 'cli') exit(1);
function stopBeforeTests(string $reason): never
{
    fwrite(STDERR, 'Stopped before tests. '.$reason.PHP_EOL);
    exit(1);
}
if (count($argv) > 2 || (isset($argv[1]) && $argv[1] !== '--check')) {
    stopBeforeTests('Use --check or no arguments.');
}
foreach (['vendor/autoload.php', 'vendor/phpunit/phpunit/phpunit', 'phpunit.reporting.xml',
    'bootstrap/app.php', 'app/Services/LocalRoadRouter.php', 'app/Services/ResponseTracking.php',
    'app/Services/IncidentAnalytics.php', 'tests/TestCase.php'] as $file) {
    if (!is_file($file)) stopBeforeTests("Missing $file. Run from the Step 48 web folder.");
}
if (is_file('bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE') !== false) {
    stopBeforeTests('Check APP_CONFIG_CACHE and clear cached configuration with php artisan config:clear.');
}
if (!extension_loaded('pdo_sqlite') || !function_exists('simplexml_load_file')) {
    stopBeforeTests('Enable pdo_sqlite and SimpleXML in CLI PHP.');
}
$file = __DIR__.'/CourseworkIntegrationTest.php';
if (!is_file($file)) stopBeforeTests('Keep the two PHP files together.');
$xml = simplexml_load_file('phpunit.reporting.xml', SimpleXMLElement::class, LIBXML_NONET);
if ($xml === false || $xml->getName() !== 'phpunit') stopBeforeTests('Invalid phpunit.reporting.xml.');
foreach (['APP_ENV'=>'testing', 'DB_CONNECTION'=>'sqlite', 'DB_DATABASE'=>':memory:', 'DB_URL'=>'',
          'SESSION_DRIVER'=>'array', 'CACHE_STORE'=>'array', 'MAIL_MAILER'=>'array', 'QUEUE_CONNECTION'=>'sync'] as $key=>$value) {
    $nodes = $xml->xpath("/phpunit/php/*[@name='$key']");
    if (count($nodes)!==1 || $nodes[0]->getName()!=='env' || (string)$nodes[0]['force']!=='true'
        || !isset($nodes[0]['value']) || (string)$nodes[0]['value']!==$value) {
        stopBeforeTests("Check forced value of $key in phpunit.reporting.xml.");
    }
}
echo "Preflight OK | testing | SQLite :memory: | array sessions, mail and cache".PHP_EOL;
if (isset($argv[1])) exit(0);

$dir = __DIR__.'/evidence-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
if (!mkdir($dir,0700)) stopBeforeTests('Extract to a writable directory.');
echo 'Evidence folder: '.basename($dir).' (UTC)'.PHP_EOL;
define('DMEAS_RUN_OUTPUT', $dir);
$_SERVER['argv'] = ['phpunit', '-c', 'phpunit.reporting.xml', '--colors=never', '--do-not-cache-result',
    '--testdox', '--testdox-text', $dir.'/checks.txt', '--log-junit', $dir.'/results.xml', $file];
$_SERVER['argc'] = count($_SERVER['argv']);
require getcwd().'/vendor/phpunit/phpunit/phpunit';
