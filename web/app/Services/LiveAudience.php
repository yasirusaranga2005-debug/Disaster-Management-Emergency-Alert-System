<?php

namespace App\Services;

use Generator;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Resolve the audience at delivery time. No model or location goes over the socket. */
final class LiveAudience
{
    public function __construct(
        private TeamDispatch $teams,
        private IncidentCommunication $messages,
        private ResponseTracking $tracking,
    ) {}

    private function accounts(?string $role = null): Builder
    {
        return DB::table('users as u')->join('roles as rc', 'rc.id', '=', 'u.role_id')
            ->where('u.active', true)->whereNotNull('u.email_verified_at')
            ->whereIn('rc.code', $role ? [$role] : array_keys(PrivateLive::ROLES))
            ->select(['u.id as uid', 'rc.code as role']);
    }

    private function send(string $scope, Builder $accounts, ?int $post = null): Generator
    {
        $channels = [];
        foreach ($accounts->lazyById(240, 'u.id', 'uid') as $account) {
            // Recheck staff room, referral and membership access, including past receipts.
            if ($post !== null && $account->role !== 'civilian'
                && !$this->messages->visible((int)$account->uid, $account->role)->where('x.post_id', $post)->exists()) {
                continue;
            }
            $channels[] = new PrivateChannel(PrivateLive::nameFor((int)$account->uid, $account->role));
            if (count($channels) === 80) {
                yield [$scope, $channels];
                $channels = [];
            }
        }
        if ($channels) yield [$scope, $channels];
    }

    private function team(int $team, int $owner, string $scope): Generator
    {
        $roster = $this->teams->roster($team)->select('user_id');
        yield from $this->send($scope, $this->accounts()->where(function ($q) use ($roster, $owner) {
            $q->where(fn ($q) => $q->where('rc.code', 'officer')->where('u.id', $owner))
                ->orWhere(fn ($q) => $q->where('rc.code', 'responder')->whereIn('u.id', $roster));
        }));
    }

    private function current(int $verification): ?object
    {
        return DB::table('verifications as v')->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->where('v.id', $verification)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as later')
                ->whereColumn('later.incident_id', 'i.id')->whereColumn('later.revision', '>', 'v.revision'))
            ->first(['v.decision', 'i.reporter_id']);
    }

    private function recipients(int $verification): Builder
    {
        return DB::table('local_alerts')->where('verification_id', $verification)->select('user_id');
    }

    public function batches(string $event, int $id, int $other): Generator
    {
        switch ($event) {
            case 'post':
                $post = DB::table('communication_posts')->where('id', $id)->first(['channel', 'verification_id']);
                if (!$post) return;
                $q = $this->accounts()->join('communication_receipts as x', 'x.user_id', '=', 'u.id')
                    ->whereColumn('x.recipient_role', 'rc.code')->where('x.post_id', $id)
                    ->whereIn('rc.code', ['officer', 'responder', 'civilian']);
                if ($post->channel === 'civilian') {
                    $v = (int)$post->verification_id;
                    if ($this->current($v)?->decision !== 'Verified') return;
                    $q->where(fn ($q) => $q->where('rc.code', 'officer')->orWhereIn('u.id', $this->recipients($v)));
                } else {
                    $q->where('rc.code', '<>', 'civilian');
                }
                yield from $this->send('messages', $q, $id);
                return;
            case 'messageRead':
                yield from $this->send('messages', $this->accounts()->where('u.id', $id)->where('rc.code', '<>', 'admin'));
                return;
            case 'alertRead':
                yield from $this->send('alerts', $this->accounts('civilian')->where('u.id', $id));
                return;
            case 'reported':
                yield from $this->send('reports', $this->accounts()->where('u.id', $id));
                yield from $this->send('review', $this->accounts('officer')->where('u.id', '<>', $id));
                return;
            case 'decision':
            case 'status':
                $case = $this->current($id);
                if (!$case) return;
                if ($case->decision === 'Verified') {
                    yield from $this->send('alerts', $this->accounts('civilian')->whereIn('u.id', $this->recipients($id)));
                }
                yield from $this->send('reports', $this->accounts()->where('u.id', $case->reporter_id));
                if ($event === 'decision') {
                    yield from $this->send('review', $this->accounts('officer')->where('u.id', '<>', $case->reporter_id));
                }
                if ($case->decision === 'Verified') {
                    // All verified roles may see changes on the shared map. No alert details here.
                    yield from $this->send('areas', $this->accounts());
                }
                return;
            case 'team':
                yield from $this->team($id, $other, 'teams');
                yield from $this->send('teams', $this->accounts('admin'));
                return;
            case 'progress':
            case 'tracking':
            case 'publication':
                $job = $this->tracking->liveAssignment($id);
                if ($job) {
                    yield from $this->team((int)$job->team_id, (int)$job->officer_id,
                        $event === 'progress' ? 'teams' : 'tracking');
                }
                if ($event === 'publication') yield from $this->send('areas', $this->accounts());
                return;
            case 'withdrawn':
                yield from $this->send('areas', $this->accounts());
                return;
            case 'staff':
                yield from $this->send('staff', $this->accounts('admin'));
                return;
        }
    }
}
