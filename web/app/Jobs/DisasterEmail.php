<?php

namespace App\Jobs;

use App\Services\{LocalAlerts, ReportLabel, ResponseProgress};
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\{ShouldBeEncrypted, ShouldQueue};
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\{Cache, DB, Log, Mail, Queue};

final class DisasterEmail implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable;

    public const LINE = 'dmeas-mail';
    public int $tries = 1;
    public int $timeout = 45;

    public function __construct(public int $verification, public ?int $recipient = null)
    {
        $this->onConnection('database')->onQueue(self::LINE);
    }

    public static function enabled(): bool
    {
        return config('dmeas_alertmap.email') === true
            && config('queue.connections.database.driver') === 'database'
            && (config('mail.mailers.'.config('mail.default').'.transport') === 'smtp'
                || (app()->environment('testing') && config('mail.default') === 'array'));
    }

    public static function afterVerification(int $id): void
    {
        if (!self::enabled()) return;
        DB::afterCommit(static function () use ($id) {
            try {
                Queue::connection('database')->push(new self($id), '', self::LINE);
            } catch (\Throwable) {
                try { Log::warning('DMEAS alert email could not be queued. Check the database worker.'); }
                catch (\Throwable) {}
            }
        });
    }

    public function handle(): void
    {
        if (!self::enabled()) return;
        try {
            if ($this->recipient === null) {
                // Only the already committed recipients. No location query or matching replay.
                DB::table('local_alerts')->where('verification_id', $this->verification)
                    ->where('created_at','>=',now('UTC')->subMinutes(15)->format('Y-m-d H:i:s.u'))
                    ->select('user_id')->chunkById(150, function ($rows) {
                        $batch = $rows->map(fn ($r) => new self($this->verification, (int)$r->user_id));
                        Queue::connection('database')->bulk($batch->all(), '', self::LINE);
                    }, 'user_id');
                return;
            }
            $row = LocalAlerts::feed($this->recipient)
                ->join('users as u','u.id','=','a.user_id')
                ->join('roles as role','role.id','=','u.role_id')
                ->where('role.code','civilian')->where('u.active',true)
                ->whereNotNull('u.email_verified_at')->whereColumn('u.email_verified_at','<=','v.decided_at')
                ->where('v.id',$this->verification)->whereIn('s.status',ResponseProgress::ROUTABLE)
                ->first(['u.email','v.confirmed_severity','v.radius_m','v.decided_at','s.status',
                    'd.name as district','i.reference',ReportLabel::category()]);
            if (!$row) return;
            $when = CarbonImmutable::parse($row->decided_at,'UTC');
            if ($when->isFuture() || $when->addMinutes(15)->lte(now('UTC'))) return;
            $only = trim((string)config('dmeas_alertmap.only'));
            if ($only !== '' && strcasecmp($only, $row->email) !== 0) return;
            $url = rtrim((string)config('app.url'), '/');
            $local = !app()->environment('production') || str_starts_with($row->category,'Test · ');
            $heading = $local ? '[DMEAS TEST] ' : '[DMEAS] ';
            $name = $row->category.' in '.$row->district;
            $title = $heading.$row->confirmed_severity.' severity | '.$name;
            $text = ($local ? "Test notification. No emergency action is requested.\n\n" : '')
                .$name."\nSeverity: ".$row->confirmed_severity."\nStatus: ".$row->status
                ."\nVerified: ".$when->setTimezone('Asia/Colombo')->format('d M Y, H:i')." (Sri Lanka)"
                ."\nConfirmed radius: ".number_format($row->radius_m)." m\nReference: ".$row->reference
                ."\n\nYour selected alert location was inside the affected area at verification."
                ."\nCheck the latest official instructions. Facility listings do not confirm access."
                ."\n\nSign in to view alerts: ".$url.route('alerts.index',[],false)
                ."\nNearby resources: ".$url.route('routing.resources',['focus'=>$row->reference],false);
            // One attempt per recipient. Avoid duplicate delivery on ambiguous SMTP failures.
            $key = 'dmeas:email:'.$this->verification.':'.$this->recipient;
            if (!Cache::add($key,true,1800)) return;
            config(['mail.mailers.'.config('mail.default').'.timeout'=>15]);
            Mail::raw($text, static fn ($message) => $message->to($row->email)->subject($title));
        } catch (\Throwable) {
            throw new \RuntimeException('DMEAS alert mail failed. Check queue and SMTP configuration.');
        }
    }
}
