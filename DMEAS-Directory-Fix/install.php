<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(1);

function haltDirectoryInstaller(string $message): never {
    fwrite(STDERR,"Stopped. $message\n");
    exit(1);
}
function sourceDirectoryInstaller(string $path): string {
    if (!is_file($path) || is_link($path) || ($data=@file_get_contents($path))===false) haltDirectoryInstaller("Cannot read $path.");
    return $data;
}
function writeDirectoryInstaller(string $path,string $bytes): void {
    $out=@fopen($path,'xb');
    if (!$out) throw new RuntimeException("Cannot create $path.");
    try {
        if (fwrite($out,$bytes)!==strlen($bytes) || !fflush($out)) throw new RuntimeException("Incomplete write at $path.");
    } catch (Throwable $e) {
        fclose($out);
        @unlink($path);
        throw $e;
    }
    fclose($out);
}
function syntaxDirectoryInstaller(string $name,string $source): void {
    if (str_ends_with($name,'.php') && !str_ends_with($name,'.blade.php')) {
        try { token_get_all($source,TOKEN_PARSE); }
        catch(Throwable) { haltDirectoryInstaller("Review PHP syntax in $name."); }
    }
}
// Only the two pieces of display copy below are optional. Never replace a local
// alerts view, a Blade expression, a push include, or a delivery policy wholesale.
function directoryAlertCopy(string $body, int $step, string $from, string $to): string
{
    if ($step === 0) {
        if (substr_count($body, $from) === 1 && !str_contains($body, $to)) {
            return str_replace($from, $to, $body);
        }
        if (!str_contains($body, $to)) echo "KEEP   alerts | Custom location hint retained.\n";
        return $body;
    }
    if ($step !== 1) haltDirectoryInstaller('Unknown alert copy step. No project files written.');

    // Only plain text at the start of a supported HTML element. In a custom
    // sentence, remove just the obsolete prefix, not the following information.
    $space = '(?:\s|\x{00A0}|&nbsp;|&#160;|&#x0*?a0;)';
    $lead = '(?P<tag><(?:p|span|small|b|strong|div)\b[^<>]*>)'.$space.'*+\K';
    $label = '(?:Coursework'.$space.'+simulation(?:'.$space.'+only)?|For'.$space.'+training'.$space.'+only|Training'.$space.'+only|Simulation'.$space.'+only)';
    $pattern = '~'.$lead.$label.'(?:'.$space.'*+[.:\x{00B7}\x{2013}\x{2014}-]'.$space.'*+|'.$space.'*+(?=</))~iu';
    $n = preg_match_all($pattern, $body, $hits, PREG_OFFSET_CAPTURE);
    if ($n === false) haltDirectoryInstaller('Cannot read alert view as UTF-8. No project files written.');
    if ($n === 0) {
        if (!str_contains($body,$to)) echo "KEEP   alerts | Local notice retained. No matching banner at the start of the text.\n";
        return $body;
    }
    if ($n !== 1) {
        haltDirectoryInstaller('Several possible banners in resources/views/alerts/index.blade.php. No project files written.');
    }
    [$text,$at] = $hits[0][0];
    $tail = substr($body,$at);
    if (str_starts_with($tail,$from)) {
        return substr_replace($body,$to,$at,strlen($from));
    }
    $legacy = 'These alerts are visible inside DMEAS. No SMS, email or device notification is sent.';
    $after = substr($tail,strlen($text));
    if (str_starts_with($after,$legacy) && preg_match('~@include\(\s*[\x22\x27]alerts\.browser-push[\x22\x27]\s*\)~',$body)) {
        echo "ADAPT  alerts | Updated the earlier inbox notice for the installed push panel.\n";
        return substr_replace($body,$to.' No SMS or email is sent.',$at,strlen($text)+strlen($legacy));
    }
    echo "ADAPT  alerts | Removed the old banner and kept the surrounding content.\n";
    return substr_replace($body,'',$at,strlen($text));
}

if($argc>2 || ($argc===2 && $argv[1]!=='--apply')) haltDirectoryInstaller('Use --apply or no arguments.');
$apply=$argc===2;
$add=[
    "app/Services/DirectoryPlaces.php",
    "app/Services/ReportLabel.php",
    "config/dmeas_directory.php",
    "public/dmeas-directory.css",
    "resources/views/finder/places.blade.php",
    "tests/Feature/DirectoryPlacesTest.php"
];
$patch = str_replace("\r\n","\n",sourceDirectoryInstaller(__DIR__.'/setup/edits.json'));
if (hash('sha256',$patch)!=='367b9e49c894df628daf4c1766eec3c2efe5406333f54d58d6b068bc691a7519') haltDirectoryInstaller('Unexpected patch file.');
$edits=json_decode($patch,true,512,JSON_THROW_ON_ERROR);
foreach (['artisan','vendor/autoload.php','bootstrap/app.php','app/Jobs/DmeasQueueProbe.php','resources/views/live-cards.blade.php','routes/dmeas-live-summary.php','app/Services/LiveUpdates.php',
    'phpunit.reporting.xml','app/Models/User.php','app/Services/PrivateLive.php','routes/dmeas-private-channel.php','routes/channels.php','routes/web.php'] as $p) {
    if (!is_file($p) || is_link($p)) haltDirectoryInstaller("Expected $p. Use the existing web folder after the Reverb and queue steps.");
}
foreach (['app','app/Jobs','app/Services','app/Http','app/Http/Controllers','routes','resources','resources/views','resources/views/auth','resources/views/finder',
    'public','config','tests','tests/Feature','storage','storage/app'] as $dir) {
    if (!is_dir($dir) || is_link($dir)) haltDirectoryInstaller("Check the folder $dir.");
}
if(!function_exists('token_get_all')) haltDirectoryInstaller('Enable the PHP tokenizer extension.');
$layout=sourceDirectoryInstaller('resources/views/auth/layout.blade.php');
if (!str_contains($layout,'$dmSigned') || substr_count($layout,'live-connection')!==1) {
    haltDirectoryInstaller('Check the DMEAS Live Fix layout. No files changed.');
}
echo "Directory 1.1 | Public facilities and updated interface wording.\n";
$pending=[]; $merged=[]; $before=[];
foreach($add as $name) {
    $new=sourceDirectoryInstaller(__DIR__.'/web/'.$name);
    syntaxDirectoryInstaller($name,$new);
    if (is_link($name)) haltDirectoryInstaller("Review symlink at $name.");
    if (file_exists($name)) {
        if(str_replace("\r\n","\n",sourceDirectoryInstaller($name))!==str_replace("\r\n","\n",$new)) haltDirectoryInstaller("Conflict at $name. No files changed.");
        echo "SAME   $name\n";
    } else {
        $pending[$name]=$new;
        echo "ADD    $name\n";
    }
}
foreach ($edits as $name=>$steps) {
    $original=sourceDirectoryInstaller($name);
    $nl=str_contains($original,"\r\n")?"\r\n":"\n";
    $copyOnly = $name === 'resources/views/alerts/index.blade.php';
    $body=$copyOnly ? $original : str_replace("\r\n","\n",$original);
    $base=$body;
    foreach($steps as $n=>[$from,$to]) {
        if ($name === 'resources/views/alerts/index.blade.php') {
            $body=directoryAlertCopy($body,$n,$from,$to);
            continue;
        }
        if (substr_count($body,$to)===1 && !str_contains(str_replace($to,'',$body),$from)) continue;
        if (substr_count($body,$from)!==1 || str_contains($body,$to)) {
            haltDirectoryInstaller("Conflict at $name, change ".($n+1).". No project files written.");
        }
        $body=str_replace($from,$to,$body);
    }
    if ($body===$base) {
        echo "SAME   $name\n";
        continue;
    }
    $before[$name]=$original;
    $merged[$name]=$copyOnly ? $body : str_replace("\n",$nl,$body);
    syntaxDirectoryInstaller($name,$merged[$name]);
    echo "MERGE  $name\n";
}
printf("Summary | ADD %d | MERGE %d | SAME %d\n",count($pending),count($merged),
    count($add)+count($edits)-count($pending)-count($merged));
if (!$apply) { echo "Preview only. Use --apply to install.\n";exit(0); }
if (!$merged && !$pending) { echo "Directory 1.1 already installed.\n";exit(0); }
$backup='storage/app/dmeas-directory-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
$added=[]; $changed=[]; $staged=[];
try {
    if($merged) {
        if (!@mkdir($backup,0700)) throw new RuntimeException('Cannot create the backup directory.');
        foreach ($before as $name=>$s) writeDirectoryInstaller($backup.'/'.str_replace('/','__',$name),$s);
        echo "Original files: $backup\n";
    }
    foreach ($merged as $name=>$new) {
        $temp=$name.'.'.bin2hex(random_bytes(6)).'.tmp';
        writeDirectoryInstaller($temp,$new);
        $staged[$name]=$temp;
    }
    foreach ($pending as $name=>$new) {
        writeDirectoryInstaller($name,$new);
        $added[$name]=$new;
    }
    foreach ($merged as $name=>$new) {
        if (is_link($name) || @file_get_contents($name)!==$before[$name] || !@rename($staged[$name],$name)) {
            throw new RuntimeException("Could not safely update $name.");
        }
        $changed[$name]=$new;
    }
    echo "Directory 1.1 installed. Refresh autoloading and caches. No .env or database changes.\n";
} catch (Throwable $e) {
    foreach ($staged as $tmp) if (is_file($tmp)) @unlink($tmp);
    $ok=true;
    foreach ($changed as $name=>$s) {
        if (is_link($name) || @file_get_contents($name)!==$s
            || @file_put_contents($name,$before[$name],LOCK_EX)!==strlen($before[$name])) $ok=false;
    }
    if($ok) foreach ($added as $name=>$s) {
        if(is_link($name)|| @file_get_contents($name)!==$s || !@unlink($name)) $ok=false;
    }
    haltDirectoryInstaller($e->getMessage().($ok?' Original files retained.':" Check $backup and the affected files before restarting."));
}
