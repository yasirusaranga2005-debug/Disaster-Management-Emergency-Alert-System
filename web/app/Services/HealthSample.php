<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class HealthSample
{
    // One sample per UTC minute, including on Windows when two scheduler instances overlap.
    public function take(): array
    {
        $time = CarbonImmutable::now('UTC');
        $row = ['sample_minute'=>intdiv($time->timestamp, 60), 'recorded_at'=>$time->format('Y-m-d H:i:s.u')];
        $base = rtrim((string)config('app.url'), '/');
        $web = 'unconfigured';
        $ms = null;
        if (in_array(parse_url($base, PHP_URL_SCHEME), ['http','https'], true)
            && parse_url($base, PHP_URL_HOST) && !parse_url($base, PHP_URL_USER)
            && !strpbrk($base, '?#')) {
            $start = hrtime(true);
            try {
                $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(4)
                    ->get($base.'/monitoring/pulse');
                $ms = $this->ms($start);
                $web = $response->status() === 204 && $response->header('X-DMEAS-Pulse') === '1'
                    ? 'online' : 'unexpected';
            } catch (Throwable) {
                $web = 'unreachable';
            }
        }

        $start = hrtime(true);
        try {
            $ok = (int)DB::selectOne('SELECT 1 AS probe')->probe === 1;
        } catch (Throwable) {
            $ok = false;
        }
        return $row + ['web_state'=>$web, 'http_ms'=>$ms, 'db_ok'=>$ok, 'db_ms'=>$ok ? $this->ms($start) : null];
    }

    private function ms(int|float $start): int
    {
        return (int)min(3600000, max(0, round((hrtime(true)-$start)/1000000)));
    }

    private function insert(array $row): bool
    {
        try {
            DB::table('system_health_checks')->insert($row);
            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    // Keep only time and response metrics if the database cannot accept the sample.
    // At most 1,440 files (rolling 24-hour buffer). Never store connection details.
    public function record(array $row): string
    {
        $dir = app()->environment('testing')
            ? storage_path('framework/testing/dmeas-health-'.getmypid())
            : storage_path('framework/dmeas-health');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Health buffer unavailable.');
        }
        $lock = fopen($dir.'/queue.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new \RuntimeException('Health buffer busy.');
        try {
            try {
                foreach (glob($dir.'/*.json') ?: [] as $file) {
                    $old = json_decode(file_get_contents($file), true);
                    if (!is_array($old) || !is_int($old['sample_minute'] ?? null)
                        || array_keys($old) !== array_keys($row)) {
                        error_log('DMEAS skipped an invalid health sample.');
                        continue;
                    }
                    $this->insert($old);
                    unlink($file);
                }
                return $this->insert($row) ? 'Saved' : 'Already sampled this minute';
            } catch (\PDOException $e) {
                $file = $dir.'/'.($row['sample_minute'] % 1440).'.json';
                if (file_put_contents($file, json_encode($row, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                    throw new \RuntimeException('Cannot buffer health sample.');
                }
                return 'Buffered';
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
