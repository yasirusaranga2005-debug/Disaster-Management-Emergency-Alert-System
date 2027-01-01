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
if($argc>2 || ($argc===2 && $argv[1]!=='--apply')) haltDirectoryInstaller('Use --apply or no arguments.');
$apply=$argc===2;
$add=[
    "app/Services/ResourceManager.php",
    "public/dmeas-manager.css",
    "resources/views/finder/manager-directory.blade.php",
    "resources/views/finder/manager-editor.blade.php",
    "resources/views/finder/manager-icon.blade.php",
    "resources/views/finder/manager-import.blade.php",
    "resources/views/finder/manager-site.blade.php",
    "resources/views/finder/manager.blade.php",
    "tests/Feature/ResourceManagerTest.php"
];
$patch = str_replace("\r\n","\n",sourceDirectoryInstaller(__DIR__.'/setup/edits.json'));
if (hash('sha256',$patch)!=='6e2db19292852cbb439fe03fd0a56aed46089410e3711069b5fe1a02aaa1b330') haltDirectoryInstaller('Unexpected patch file.');
$edits=json_decode($patch,true,512,JSON_THROW_ON_ERROR);
foreach (['artisan','vendor/autoload.php','bootstrap/app.php','app/Services/DirectoryPlaces.php','resources/views/finder/manage.blade.php','public/dmeas-finder.css','public/dmeas-directory.css',
    'phpunit.reporting.xml','app/Models/User.php','app/Services/PrivateLive.php','routes/dmeas-private-channel.php','routes/channels.php','routes/web.php'] as $p) {
    if (!is_file($p) || is_link($p)) haltDirectoryInstaller("Expected $p. Use the existing web folder after Directory 1.1.");
}
foreach (['app','app/Jobs','app/Services','app/Http','app/Http/Controllers','routes','resources','resources/views','resources/views/auth','resources/views/finder',
    'public','config','tests','tests/Feature','storage','storage/app'] as $dir) {
    if (!is_dir($dir) || is_link($dir)) haltDirectoryInstaller("Check the folder $dir.");
}
if(!function_exists('token_get_all')) haltDirectoryInstaller('Enable the PHP tokenizer extension.');
echo "Resource Manager 2 | Admin directory, imports, filters and deactivation.\n";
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
    $body=str_replace("\r\n","\n",$original);
    $base=$body;
    foreach($steps as $n=>[$from,$to]) {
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
    $merged[$name]=str_replace("\n",$nl,$body);
    syntaxDirectoryInstaller($name,$merged[$name]);
    echo "MERGE  $name\n";
}
printf("Summary | ADD %d | MERGE %d | SAME %d\n",count($pending),count($merged),
    count($add)+count($edits)-count($pending)-count($merged));
if (!$apply) { echo "Preview only. Use --apply to install.\n";exit(0); }
if (!$merged && !$pending) { echo "Resource Manager 2 already installed.\n";exit(0); }
$backup='storage/app/dmeas-resource-manager-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4));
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
    echo "Resource Manager 2 installed. Refresh autoloading and caches. No .env or database changes.\n";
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
