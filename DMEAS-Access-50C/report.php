<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !defined('DMEAS_EVIDENCE_50C')) exit(1);

// Only display fixed endpoint names, aggregate results and test titles. No failure traces.
function report50C(string $dir, array $cases, array $lines, bool $done, int $checks, int $bad, int $n): void
{
    $fh=fopen($dir.'/access-matrix.csv','rb');
    if (!$fh) stop50C('Cannot open the matrix.');
    fgetcsv($fh,0,',','"','');
    $by=[]; $totals=[200=>0,401=>0,403=>0];

    while (($record=fgetcsv($fh,0,',','"',''))!==false) {
        if (count($record)!==5) continue;
        [$person,$route,$want,$got,$match]=$record;
        $by[$route][$person]=[(int)$want,(int)$got,$match==='PASS'];

        if (isset($totals[$got])) $totals[$got]++;
    }
    fclose($fh);
    $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $roles=['civilian'=>'Civilian','officer'=>'Officer','responder'=>'Responder','admin'=>'Admin'];
    $table=static function(array $roles,string $suffix, bool $feeds) use ($esc,$by) {
        echo '<div class="wrap"><table><thead><tr><th>GET request</th>';
        foreach ($roles as $name) echo '<th>'.$esc($name).'</th>';
        echo '</tr></thead><tbody>';
        foreach ($by as $route=>$results) {
            $path=substr($route,4);
            $isFeed=str_contains($path,'/updates') || in_array($path,[
                '/live/summary?overview=1','/messages/unread','/alerts/push','/analytics/export.csv'
            ],true);
            if ($feeds!==$isFeed) continue;
            echo '<tr><td><code>'.$esc($path).'</code></td>';
            foreach ($roles as $role=>$name) {
                $cell=$results[$role.$suffix]??null;
                if ($cell===null) { echo '<td>—</td>';continue; }
                [$want,$got,$pass]=$cell;
                $colour=$pass?'s'.$got:'miss';
                $value=$pass?$got:$got.' / '.$want;
                echo '<td><span class="code '.$colour.'">'.$esc($value).'</span></td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    };
    $full=['guest'=>'Guest']+$roles;
    ob_start();
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'">
<title>Access control · DMEAS · Step 50C</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#edf3f7;color:#16334a;font:15px/1.4 system-ui,sans-serif}
main{max-width:1040px;margin:30px auto;padding:0 16px}
section{border:1px solid #d5e1e9;margin-bottom:18px;border-radius:14px;background:white;overflow:hidden;padding:24px}
header{background:#1e3a54;color:white;margin:-24px -24px 19px;padding:22px 24px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
small{font-weight:700;letter-spacing:1.2px;color:#a5e2de}h1{font-size:26px;line-height:1.2;margin:6px 0 0}h2{font-size:20px;margin:19px 0 7px}h3{margin:18px 0 8px;font-size:16px}
p{margin:8px 0 13px;color:#486277;font-size:14px}header div:last-child{font-size:13px;text-align:right;color:#d2e2ef}
.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:14px 0}
.grid div{background:#f1f6fa;font-size:13px;color:#31526b;border-radius:8px;padding:13px 16px}
.grid b{display:block;font-size:24px;color:#173650}
.wrap{overflow:auto;border:1px solid #d9e4eb;border-radius:7px;margin-bottom:10px}
table{border-collapse:collapse;width:100%;font-size:13px;font-variant-numeric:tabular-nums}
th{background:#e8f1f7;padding:10px 9px}td{text-align:center;padding:6px 8px;border-top:1px solid #e4ecf2}
td:first-child,th:first-child{text-align:left;padding-left:13px}tbody tr:nth-child(even){background:#f9fbfc}
.code{display:inline-block;min-width:42px;padding:2px 6px;border-radius:5px;font-size:12px;font-weight:700}
.s200,.grid .good{color:#0c6753;background:#ddf6ed}.s401{color:#63508c;background:#f2ecfc}.s403{color:#245475;background:#e4effb}.miss,.grid .miss{color:#9e2820;background:#ffe9e7}
.legend{display:flex;flex-wrap:wrap;gap:5px 16px;color:#455c6c;font-size:13px;align-items:center;margin-bottom:13px}
code{font-size:12px}.tests td:first-child{white-space:normal}footer{font-size:12px;color:#496379;margin-top:14px}
@media(max-width:670px){.grid{grid-template-columns:1fr 1fr}main{padding:0 8px;margin:8px auto}section{padding:13px}header{margin:-13px -13px 14px;padding:15px}header div:last-child{text-align:left}.wrap table:not(.tests){min-width:610px}}
@page{size:A4;margin:11mm}
@media print{
 body{background:white;font:10pt/1.2 Arial,sans-serif;print-color-adjust:exact;-webkit-print-color-adjust:exact}
 main,section{padding:0;margin:0;max-width:none;border:none;border-radius:0;overflow:visible}
 section+section{break-before:page}header{margin:0 0 8px;padding:11px 12px}h1{font-size:17pt}h2{font-size:13pt;margin:11px 0 4px}h3{font-size:11pt;margin:9px 0 4px}
 p,footer,header div:last-child,.legend{font-size:9pt;margin:6px 0}small{font-size:8pt}
 .grid{margin:8px 0;gap:6px}.grid div{padding:7px 9px;font-size:9pt}.grid b{font-size:15pt}
 .wrap{overflow:visible;border:0;margin:0}.code{font-size:8pt;min-width:28px;padding:2px}
 table{font-size:8.5pt}td,th,td:first-child,th:first-child{padding:3px 4px}code{font-size:8pt}
 section:nth-of-type(2) :is(td,th){padding:1.35px 4px;line-height:1.1}
 section:nth-of-type(2) .code{padding:1px}
 tr{break-inside:avoid}
}
</style>
<main>
<section>
<header><div><small>DMEAS &nbsp; / &nbsp; STEP 50C</small><h1>Access control report</h1></div>
<div><?= $esc($lines[1]) ?><br><?= $esc(basename($dir)) ?></div></header>
<div class="grid">
<div class="<?= $done?'good':'miss' ?>">Run result<b><?= $done?'PASS':'CHECK' ?></b></div>
<div>PHPUnit tests<b><?= count($cases) ?></b></div><div>Assertions<b><?= number_format($checks) ?></b></div>
<div>GET access checks<b><?= $n ?></b></div></div>
<p><?= $esc($lines[2]) ?> · <?= $esc($lines[4]) ?></p>
<p>This run used test accounts, in-memory SQLite and simulated broadcasting. The matrix covers 37 GET endpoints. Page 3 also covers write permissions and data privacy.</p>
<?php if (!$done): ?><p class="miss">Check the console and the local test output before using this report. A partial run cannot confirm access rules.</p><?php endif ?>
<h2>Dashboard and page access</h2>
<p>Each cell shows the observed HTTP status. Signed-in columns use active, verified accounts. Guest requests use JSON headers to check authentication directly.</p>
<div class="legend"><span><b class="code s200">200</b> Allowed</span><span><b class="code s401">401</b> Sign-in required</span><span><b class="code s403">403</b> Forbidden</span><span>Mismatch shown as observed / expected</span></div>
<?php $table($full,'',false) ?>
<footer>All GET access checks · <?= $totals[200] ?> allowed · <?= $totals[401] ?> sign-in required · <?= $totals[403] ?> forbidden · <?= $bad ?> mismatches</footer>
</section>
<section>
<header><div><small>DMEAS &nbsp; / &nbsp; STEP 50C</small><h1>Live data and exports</h1></div><div><?= $esc($lines[1]) ?></div></header>
<h3>Guest and verified accounts</h3>
<?php $table($full,'',true) ?>
<h3>Unverified accounts</h3>
<?php $table($roles,' unverified',true) ?>
<h3>Inactive accounts</h3>
<?php $table($roles,' inactive',true) ?>
<footer>The last two tables cover feeds normally available to each role. A dash means this combination was outside the test. The local runner saves the expected and observed values in access-matrix.csv.</footer>
</section>
<section>
<header><div><small>DMEAS &nbsp; / &nbsp; STEP 50C</small><h1>Test results</h1></div><div><?= $esc($lines[1]) ?></div></header>
<p>The final four tests cover resource publishing, location privacy, consent for route previews and the data displayed in analytics charts.</p>
<div class="wrap"><table class="tests"><thead><tr><th>Test</th><th>Assertions</th><th>Result</th></tr></thead><tbody>
<?php foreach ($cases as $item):
$title=ucfirst(str_replace('_',' ',preg_replace('/^test_/','',(string)$item['name'])));
$title=preg_replace_callback('/ with data set "(civilian|officer|responder|admin)"$/', static fn($m)=>' · '.ucfirst($m[1]), $title);
$title=strtr($title,[
    'Live feeds and csv obey role rules and are not cached'=>'Role permissions and cache controls on live feeds and CSV exports',
    'Role dashboard and page permissions'=>'Dashboard and page permissions',
    'Unverified users keep verification but lose protected feeds'=>'Unverified accounts can verify their email but cannot read private feeds',
    'Inactive accounts cannot receive their previous feeds'=>'Inactive accounts lose access to their feeds',
    'A denied catalogue change leaves no row or history then one admin save succeeds'=>'Only the authorised catalogue change creates a record and history entry',
    'Only verified admin can publish import or deactivate resources'=>'Only an active, verified admin can publish, import or deactivate resources',
    'New location does not grant earlier alert news or read permission'=>'Changing location does not grant access to earlier alerts',
    'Admin staff disable takes effect on the next summary and review request'=>'Disabling a staff account blocks the next summary and review requests',
    'Only the reporter reads own history and notes are private'=>'Report history is restricted to its owner and internal notes remain private',
]);
$pass=!isset($item->error) && !isset($item->failure) && !isset($item->skipped);
?>
<tr><td><?= $esc($title) ?></td><td><?= (int)$item['assertions'] ?></td><td><span class="code <?= $pass?'s200':'miss' ?>"><?= $pass?'Pass':'Check' ?></span></td></tr>
<?php endforeach ?>
</tbody></table></div>
<footer>Scope limits include MySQL permissions, live message delivery, browser location prompts and concurrent traffic. These require separate checks.</footer>
</section>
</main>
</html>
<?php
    if (file_put_contents($dir.'/report.html',ob_get_clean())===false) stop50C('Cannot write report.html.');
}

