<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ExampleReview
{
    public static function tools(): bool
    {
        return app()->environment('local', 'testing') && config('dmeas_cleanup.training_tools') === true;
    }

    // Text matches are for review only. A word in a report is not evidence it is fictitious.
    public static function flagged(?string $text): bool
    {
        return preg_match('/(?<![\pL\pN])(?:demo|test|sample|course\s*work|drill|simulation|simulated|fictional|dummy|training only)(?!\pL)/iu', $text ?? '') === 1;
    }

    // Only a whole numbered label can be selected. Never strip a word from an actual report.
    public static function numbered(string $title): bool
    {
        return preg_match('/\A(?:TEST|DEMO|DRILL|SAMPLE|COURSEWORK)[ _-]?[0-9]{1,8}\z/iD', trim($title)) === 1;
    }

    public static function localDatabase(): bool
    {
        if (!app()->environment('local', 'testing')) return false;
        $db = DB::connection();
        if (app()->environment('testing')) {
            return $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        }
        return $db->getDriverName() === 'mysql' && $db->getDatabaseName() === 'dmeas_db'
            && in_array($db->getConfig('host'), ['127.0.0.1','localhost','::1'], true)
            && (int)$db->getConfig('port') === 3306 && !$db->getConfig('unix_socket')
            && !$db->getConfig('read') && !$db->getConfig('write');
    }

    private static function folder(): ?string
    {
        if (!self::localDatabase()) return null;
        if (app()->environment('testing')) {
            $token = config('dmeas_cleanup.test_folder');
            if (!is_string($token) || !preg_match('/\A[a-f0-9]{16}\z/', $token)) return null;
            return storage_path('framework/testing/cleanup-'.$token);
        }
        return storage_path('app/dmeas-private/cleanup-v1');
    }

    // Fail visible on missing or invalid local preferences. Only reference codes and
    // a terminal event ID are stored. No names, contact details, messages or pins.
    public static function saved(): array
    {
        $folder = self::folder();
        if (!$folder || !is_dir($folder) || is_link($folder) || is_link(dirname($folder))) return [];
        $saved = [];
        foreach (@scandir($folder) ?: [] as $file) {
            if (!preg_match('/\A([1-9][0-9]{0,17})\.json\z/', $file, $match)) continue;
            $path = $folder.'/'.$file;
            if (!is_file($path) || is_link($path)) continue;
            $data = json_decode((string) @file_get_contents($path, false, null, 0, 512), true);
            if (is_array($data) && is_string($data['ref'] ?? null)
                && preg_match('/\ADMEAS-[0-9A-Z]{26}\z/', $data['ref'])
                && is_int($data['event'] ?? null) && $data['event'] > 0) {
                $saved[(int)$match[1]] = $data;
            }
        }
        return $saved;
    }

    public static function reports()
    {
        return DB::table('incidents as i')
            ->leftJoin('status_events as s','s.incident_id','=','i.id')
            ->whereNotExists(fn($q) => $q->selectRaw('1')->from('status_events as newer')
                ->whereColumn('newer.incident_id','i.id')->whereColumn('newer.sequence_no','>','s.sequence_no'))
            ->select(['i.id','i.reference','i.title','s.id as event','s.status','s.sequence_no']);
    }

    public static function reason(object $row): ?string
    {
        if (!self::numbered($row->title)) return 'Text match only';
        if (!in_array($row->status, ['Closed','Rejected'], true)) return 'Open or pending';
        $decisions = DB::table('verifications')->where('incident_id',$row->id);
        $latest = (clone $decisions)->orderByDesc('revision')->value('decision');
        if ($latest !== ($row->status === 'Closed' ? 'Verified' : 'Rejected')) return 'Check history';
        $ids = $decisions->select('id');
        if (DB::table('assignments as j')->join('referrals as r','r.id','=','j.referral_id')
            ->leftJoin('assignment_releases as stop','stop.assignment_id','=','j.id')
            ->whereNull('stop.assignment_id')->whereIn('r.verification_id',clone $ids)->exists()) return 'Active assignment';
        if (DB::table('local_alerts')->whereIn('verification_id',clone $ids)
            ->where('read_sequence','<',$row->sequence_no)->exists()) return 'Unread alerts';
        if (DB::table('communication_receipts as cr')->join('communication_posts as cp','cp.id','=','cr.post_id')
            ->whereIn('cp.verification_id',clone $ids)->whereNull('cr.read_at')->exists()) return 'Unread communications';
        if (DB::table('push_deliveries as p')->join('status_events as se','se.id','=','p.event_id')
            ->where('se.incident_id',$row->id)->whereIn('p.state',['queued','retry','sending'])->exists()) return 'Pending delivery';
        if (DB::table('incident_corrections')->where('incident_id',$row->id)->exists()) return 'Corrected report';
        return null;
    }

    // Scope this preference to the three list/count reads only. Do not add a model
    // global scope or filter live alerts, incident maps, dispatch or routing queries.
    public static function hidden(): array
    {
        $prefs = self::saved();
        if (!$prefs) return [];
        $hidden = [];
        foreach (array_chunk(array_keys($prefs), 100) as $ids) {
            foreach (self::reports()->whereIn('i.id',$ids)->get() as $row) {
                $p = $prefs[$row->id];
                if ($p['ref'] === $row->reference && $p['event'] === (int)$row->event && !self::reason($row)) {
                    $hidden[] = $row->reference;
                }
            }
        }
        return $hidden;
    }

    // Only the local Artisan command can change display preferences. No SQL writes.
    public static function choose(int $id, string $reference, int $event): void
    {
        $folder = self::folder();
        if (!app()->runningInConsole() || !$folder || $id < 1 || $event < 1
            || !preg_match('/\ADMEAS-[0-9A-Z]{26}\z/', $reference)) throw new RuntimeException('Invalid selection.');
        $row = self::reports()->where('i.id',$id)->first();
        if (!$row || $row->reference !== $reference || (int)$row->event !== $event || self::reason($row)) {
            throw new RuntimeException('Recheck report.');
        }
        if (is_link(dirname($folder)) || is_link($folder)
            || (!is_dir($folder) && !@mkdir($folder,0700,true) && !is_dir($folder))) {
            throw new RuntimeException('Private folder unavailable.');
        }
        $path = $folder.'/'.$id.'.json';
        $file = @fopen($path, 'xb');
        if (!$file) throw new RuntimeException('Preference already set or unavailable.');
        $text = json_encode(['ref'=>$reference,'event'=>$event], JSON_THROW_ON_ERROR);
        $ok = fwrite($file,$text) === strlen($text) && fflush($file);
        fclose($file);
        if (!$ok) {
            @unlink($path);
            throw new RuntimeException('Incomplete preference.');
        }
    }

    public static function restore(int $id): bool
    {
        if (!app()->runningInConsole() || !isset(self::saved()[$id])) return false;
        $path = self::folder().'/'.$id.'.json';
        return is_file($path) && !is_link($path) && @unlink($path);
    }
}
