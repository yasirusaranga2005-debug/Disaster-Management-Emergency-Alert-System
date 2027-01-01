<?php

namespace App\Console\Commands;

use App\Services\{DirectoryPlaces, ExampleReview, ResourceDirectory};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReviewExamples extends Command
{
    protected $signature = 'dmeas:cleanup
        {--review : Show record numbers locally without free text}
        {--hide= : Hide one eligible numbered example from ordinary lists}
        {--restore= : Show a previously hidden example again}';
    protected $description = 'Check the local DMEAS database for possible examples. No database changes.';

    private string $stage = 'database check';

    public function handle(): int
    {
        try {
            if (!ExampleReview::localDatabase()) {
                $this->error('Use the local dmeas_db connection with the normal app account.');
                return self::FAILURE;
            }
            if (app()->environment('local')) {
                $identity = DB::selectOne('SELECT CURRENT_USER() AS account_name, DATABASE() AS db_name');
                if ($identity->account_name !== 'dmeas_app@localhost' || $identity->db_name !== 'dmeas_db') {
                    $this->error('Use dmeas_app@localhost on dmeas_db.');
                    return self::FAILURE;
                }
            }
            $hide = $this->option('hide');
            $restore = $this->option('restore');
            $review = $this->option('review');
            if ((int)($hide !== null)+(int)($restore !== null)+(int)$review > 1) {
                $this->error('Use one option at a time.');
                return self::INVALID;
            }
            if ($hide !== null || $restore !== null) {
                $this->stage = 'local display preference';
                return $this->change($hide ?? $restore, $restore !== null);
            }
            $this->info('Local DMEAS | Read-only scan | No database changes');
            $this->line('Training tools: '.(ExampleReview::tools() ? 'ON' : 'OFF')
                .' | Sample resources: '.(DirectoryPlaces::examples() ? 'ON' : 'OFF')
                .' | Exact public centres: '.(ExampleReview::tools() && config('incident_map.exact_demo') === true ? 'ON' : 'OFF'));
            if ($review) $this->warn('Record numbers are for local review. Share only the summary.');
            $this->scan($review);
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Stopped at '.$this->stage.'. Check local settings, file access and app grants. Database unchanged.');
            return self::FAILURE;
        }
    }

    private function change(string $input, bool $restore): int
    {
        if (!preg_match('/\A[1-9][0-9]{0,17}\z/', $input)) {
            $this->error('Choose one numeric report ID from --review.');
            return self::INVALID;
        }
        $id = (int)$input;
        if ($restore) {
            if (!ExampleReview::restore($id)) {
                $this->error('No removable local preference found.');
                return self::FAILURE;
            }
            $this->info('Local display preference removed. Database unchanged.');
            return self::SUCCESS;
        }
        $row = ExampleReview::reports()->where('i.id',$id)->first();
        if (!$row || ExampleReview::reason($row) || isset(ExampleReview::saved()[$id])) {
            $this->error('Ineligible or already selected. Run --review.');
            return self::FAILURE;
        }
        $this->line('Report #'.$id.' | '.trim($row->title).' | '.$row->status.' | reference ends '.substr($row->reference,-6));
        $this->warn('Only choose an exercise you have confirmed. This affects local lists for all users.');
        $this->line('My reports, the report count and read closed alerts will omit this entry. History and analytics stay intact.');
        if (!$this->input->isInteractive() || $this->ask('Type HIDE '.$id.' to confirm') !== 'HIDE '.$id) {
            $this->line('Cancelled. No changes.');
            return self::FAILURE;
        }
        ExampleReview::choose($id, $row->reference, (int)$row->event);
        $this->info('Local preference saved. Database unchanged. Undo with php artisan dmeas:cleanup --restore='.$id);
        return self::SUCCESS;
    }

    private function scan(bool $review): void
    {
        $summary = [];
        $this->stage = 'incident review';
        $saved = ExampleReview::saved();
        $hidden = ExampleReview::hidden();
        $n = $possible = $eligible = $protected = 0;
        foreach (ExampleReview::reports()->addSelect(['i.description','i.landmark'])->orderBy('i.id')->lazy(100) as $r) {
            $n++;
            if (!ExampleReview::flagged($r->title) && !ExampleReview::flagged($r->description)
                && !ExampleReview::flagged($r->landmark)) continue;
            $possible++;
            $reason = ExampleReview::reason($r);
            if (in_array($r->reference, $hidden, true)) {
                $state = 'Hidden locally';
            } elseif (isset($saved[$r->id])) {
                $state = 'Changed, visible again';
                $protected++;
            } elseif ($reason) {
                $state = $reason;
                $protected++;
            } else {
                $state = 'Eligible after review';
                $eligible++;
            }
            if ($review) {
                $label = ExampleReview::numbered($r->title) ? trim($r->title) : 'Unconfirmed match';
                $this->line('Report #'.(int)$r->id.' | '.$label.' | reference ends '.preg_replace('/[^A-Z0-9]/','?',substr($r->reference,-6)).' | '.$state);
            }
        }
        $summary[] = ['Incident reports',$n,$possible,"$eligible eligible, $protected protected, ".count($hidden).' hidden locally'];
        if ($review) foreach (array_keys($saved) as $id) $this->line('Saved display preference for report #'.$id);
        $this->stage = 'resource review';
        $n = $samples = $inspect = 0;
        foreach (ResourceDirectory::latest()->orderBy('r.resource_key')
            ->get(['r.name','r.resource_key','r.revision','r.description','r.kind','r.route_name']) as $r) {
            $n++;
            $example = DirectoryPlaces::sample($r);
            if (!$example && !ExampleReview::flagged($r->name) && !ExampleReview::flagged($r->description)
                && !ExampleReview::flagged($r->route_name)) continue;
            $example ? $samples++ : $inspect++;
            if ($review) $this->line('Resource '.$this->safeKey($r->resource_key).' v'.(int)$r->revision
                .' | '.($example ? 'Sample rule' : 'Check description or route in Manage resources'));
        }
        $summary[] = ['Latest resources',$n,$samples+$inspect,"$samples sample rules, $inspect to review"];
        $tables = [
            ['Authorities','authorities',['name'],'Check routing and team links'],
            ['Response teams','response_teams',['name'],'Check active assignments first'],
            ['Disaster types','disaster_categories',['name'],'Review under Reporting lists'],
            ['Districts','districts',['name'],'Review under Reporting lists'],
            ['Account names','users',['name'],'Private review only'],
            ['Messages','communication_posts',['body'],'Preserve message history'],
            ['Status notes','status_events',['note'],'Preserve incident history'],
            ['Officer decisions','verifications',['reason'],'Preserve decisions'],
            ['Corrections','incident_corrections',['corrected_value','reason'],'Preserve corrections'],
            ['Team notes','assignment_events',['note'],'Preserve team history'],
            ['List changes','catalogue_changes',['old_name','new_name','reason'],'Preserve change history'],
        ];
        foreach ($tables as [$area,$table,$fields,$action]) {
            $this->stage=$area;
            $n=$hits=$active=0;
            $hasActive=in_array($table,['authorities','response_teams','disaster_categories','districts','users'],true);
            $cols=['id', ...$fields];
            if ($hasActive) $cols[]='active';
            foreach (DB::table($table)->select($cols)->orderBy('id')->lazyById(200) as $r) {
                $n++;
                foreach ($fields as $field) {
                    if (!ExampleReview::flagged($r->{$field})) continue;
                    $hits++;
                    if ($hasActive && $r->active) $active++;
                    if ($review && $hasActive && $table !== 'users') {
                        $this->line($area.' #'.(int)$r->id.' | '.($r->active?'Active':'Inactive').' | '.$action);
                    }
                    break;
                }
            }
            $summary[]=[$area,$n,$hits,$hits ? (($hasActive ? "$active active. " : '').$action) : '-'];
        }
        $this->stage='monitoring';
        $summary[]=['System error log',DB::table('system_error_logs')->count(),
            DB::table('system_error_logs')->where('category','demo')->count(),'Keep diagnostic records'];
        $this->stage='interface files';
        $summary[]=$this->interfaceSummary($review);
        $this->table(['Area','Checked','Matches','Review'], $summary);
        $this->line('Matches are clues only. Names, descriptions, messages and locations are not printed.');
        $this->line('No records were deleted, modified or sent. Active incidents and pending reports stay visible.');
    }

    // Check the installed interface too. Local edits can differ from the release.
    // Never print line contents or scan storage, uploaded files, credentials or vendor packages.
    private function interfaceSummary(bool $review): array
    {
        $checked=$matches=0;
        foreach ([resource_path('views')=>'blade.php', public_path()=>'js'] as $root=>$ext) {
            if (!is_dir($root) || is_link($root)) continue;
            if ($ext==='js') {
                $files=glob($root.'/dmeas-*.js') ?: [];
            } else {
                $files=[];
                $iterator=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $entry) {
                    if ($entry->isFile() && !$entry->isLink() && str_ends_with($entry->getFilename(),'.blade.php')) {
                        $files[] = $entry->getPathname();
                    }
                }
            }
            foreach ($files as $path) {
                if (is_link($path) || !is_file($path)) continue;
                $short = str_replace('\\','/',substr($path,strlen($root)+1));
                if (!preg_match('~\A[A-Za-z0-9_./-]+\z~', $short)) continue;
                $checked++;
                $lines = new \SplFileObject($path,'r');
                foreach ($lines as $index=>$line) {
                    if (!is_string($line) || !preg_match('/\b(?:course\s*work|simulation only|for training only|training only|demo only|demo centres shown|training data only)\b/i', $line)) continue;
                    $matches++;
                    if ($review) $this->line('Check wording in '.($ext==='js'?'public/':'resources/views/').$short.' line '.($index+1));
                }
            }
        }
        return ['Interface files',$checked,$matches,'Review matched lines manually'];
    }

    private function safeKey(string $key): string
    {
        return preg_match('/\A[A-Z0-9-]{1,40}\z/', $key) ? $key : '[unrecognised key]';
    }
}
