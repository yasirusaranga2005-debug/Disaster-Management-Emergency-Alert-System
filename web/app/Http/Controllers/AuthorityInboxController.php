<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Services\ResponseProgress;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AuthorityInboxController extends Controller
{
    private const SIZE = 8;

    // The office owns the inbox. The original verifying officer still owns team dispatch.
    // Reuse this exact access scope on the page, live fragments and writes.
    private function visible(int $officer): Builder
    {
        return DB::table('referrals as r')
            ->join('authorities as a', 'a.id', '=', 'r.authority_id')
            ->join('officer_authorities as oa', 'oa.authority_id', '=', 'a.id')
            ->join('users as reader', 'reader.id', '=', 'oa.user_id')
            ->join('roles as role_check', 'role_check.id', '=', 'reader.role_id')
            ->join('verifications as v', 'v.id', '=', 'r.verification_id')
            ->join('incidents as i', 'i.id', '=', 'v.incident_id')
            ->join('districts as d', 'd.id', '=', 'i.district_id')
            ->join('disaster_categories as c', 'c.id', '=', 'i.category_id')
            ->join('status_events as s', 's.incident_id', '=', 'i.id')
            ->where('oa.user_id', $officer)->where('oa.active', true)->where('a.active', true)
            ->where('reader.active', true)->whereNotNull('reader.email_verified_at')
            ->where('role_check.code', 'officer')->where('i.reporter_id', '<>', $officer)
            ->whereColumn('a.district_id', 'i.district_id')
            ->whereColumn('r.routed_by', 'v.officer_id')->where('v.decision', 'Verified')
            ->whereIn('s.status', [...ResponseProgress::ROUTABLE, ResponseProgress::CONTROLLED, 'Closed'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('verifications as next_v')
                ->whereColumn('next_v.incident_id', 'i.id')->whereColumn('next_v.revision', '>', 'v.revision'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('status_events as next_s')
                ->whereColumn('next_s.incident_id', 'i.id')->whereColumn('next_s.sequence_no', '>', 's.sequence_no'));
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'box' => ['nullable', 'string', 'in:pending,received,history'],
            'q' => ['nullable', 'string', 'max:150'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
    }

    public function index(Request $request)
    {
        Gate::authorize('reviewAny', Incident::class);
        $data = $this->filters($request);
        $q = trim($data['q'] ?? '');
        $box = $data['box'] ?? 'pending';
        $source = $this->visible((int) $request->user()->getKey())
            ->leftJoin('referral_receipts as rc', 'rc.referral_id', '=', 'r.id');

        if ($q !== '') {
            $pattern = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $source->where(function (Builder $search) use ($pattern) {
                foreach (['i.title', 'i.reference', 'c.name', 'd.name', 'a.name'] as $column) {
                    $search->orWhereRaw("$column LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        // Select only fields that the receiving office needs. No reporter, files or internal notes.
        $source->select([
            'r.id', 'r.routed_at', 'a.name as office', 'i.reference', 'i.title',
            'c.name as category', 'd.name as district', 'v.confirmed_severity as severity',
            'v.radius_m', 's.status', 'rc.acknowledged_by', 'rc.acknowledged_at',
        ])->selectRaw("CASE WHEN s.status IN (?, ?) THEN 'history'
            WHEN rc.referral_id IS NULL THEN 'pending' ELSE 'received' END AS tray",
            [ResponseProgress::CONTROLLED, 'Closed']);

        $inbox = DB::query()->fromSub($source, 'inbox');
        $counts = ['pending' => 0, 'received' => 0, 'history' => 0];
        foreach ((clone $inbox)->selectRaw('tray, COUNT(*) as amount')->groupBy('tray')->get() as $stat) {
            $counts[$stat->tray] = (int) $stat->amount;
        }
        $page = min((int) ($data['page'] ?? 1), max(1, (int) ceil($counts[$box] / self::SIZE)));
        $rows = $inbox->leftJoin('users as staff', 'staff.id', '=', 'inbox.acknowledged_by')
            ->leftJoin('automatic_referrals as ar', 'ar.referral_id', '=', 'inbox.id')
            ->where('inbox.tray', $box)
            ->orderByDesc($box === 'received' ? 'inbox.acknowledged_at' : 'inbox.routed_at')
            ->orderByDesc('inbox.id')->forPage($page, self::SIZE)
            ->get(['inbox.*', 'staff.name as receiver', 'ar.referral_id as auto_id']);
        $pager = new LengthAwarePaginator($rows, $counts[$box], self::SIZE, $page, [
            'path' => route('routing.inbox'), 'query' => compact('box', 'q'),
        ]);

        /** @var \Illuminate\View\View $view */
        $view = view('routing.inbox', compact('pager', 'box', 'q', 'counts'));
        $html = $request->header('X-DMEAS-Panel') === 'list' ? $view->fragment('list') : $view->render();
        return response($html)->header('Cache-Control', 'private, no-store');
    }

    public function acknowledge(Request $request, string $referral)
    {
        Gate::authorize('reviewAny', Incident::class);
        $data = $this->filters($request);
        $id = (int) $request->user()->getKey();

        try {
            $created = DB::transaction(function () use ($id, $referral) {
                // Keep current account, membership and authority checks inside the transaction.
                $item = $this->visible($id)->where('r.id', $referral)->sharedLock()
                    ->first(['r.id', 's.status']);
                abort_unless($item, 404);
                if (DB::table('referral_receipts')->where('referral_id', $item->id)->exists()) {
                    return false;
                }
                abort_unless(in_array($item->status, ResponseProgress::ROUTABLE, true), 409,
                    'This incident has moved to history. Reload the inbox.');
                DB::table('referral_receipts')->insert([
                    'referral_id' => $item->id,
                    'acknowledged_by' => $id,
                    'acknowledged_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ]);

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // A colleague may have confirmed the same referral at the same time.
            if (!DB::table('referral_receipts')->where('referral_id', $referral)->exists()) {
                throw $e;
            }
            $created = false;
        }
        $message = $created ? 'Receipt saved. No team was dispatched.' : 'This office already acknowledged the referral.';
        if ($request->expectsJson()) {
            return response()->json(compact('created', 'message'), $created ? 201 : 200,
                ['Cache-Control' => 'private, no-store']);
        }
        return to_route('routing.inbox', ['box' => 'received', 'q' => $data['q'] ?? ''])
            ->with('notice', $message);
    }
}
