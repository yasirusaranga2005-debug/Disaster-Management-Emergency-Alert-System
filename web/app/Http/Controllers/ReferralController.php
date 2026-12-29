<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\User;
use App\Services\ResponseProgress;
use App\Services\OfficerIncidentList;
use App\Services\VerificationRouting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReferralController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('reviewAny', Incident::class);
        $id = (int) $request->user()->getKey();
        $source = VerificationRouting::cases($id)
            ->where(function ($q) {
                $q->whereIn('s.status', ResponseProgress::ROUTABLE)->orWhereExists(fn ($r) => $r
                    ->selectRaw('1')->from('referrals')->whereColumn('referrals.verification_id', 'v.id'));
            });
        $filters = OfficerIncidentList::read($request, $source);
        $incidentIds = $filters['pager']->getCollection()->pluck('incident_id');
        $cases = $source->leftJoin('verified_zones as z', 'z.verification_id', '=', 'v.id')
            ->whereIn('i.id', $incidentIds)->get([
            'v.radius_m', 'z.verification_id as zone_id', 'z.suggested_radius_m',
            'v.id', 'v.incident_id', 'v.confirmed_severity', 'v.decided_at', 'i.title', 'i.reference',
            'd.name as district', 'c.name as category', 's.status',
        ]);
        $ids = $cases->pluck('id');
        $options = VerificationRouting::matches($id)->whereIn('v.id', $ids)->orderBy('a.name')
            ->get(['v.id as verification_id', 'a.id', 'a.name', 'a.type', 'a.version'])
            ->groupBy('verification_id');
        $past = DB::table('referrals as r')->join('authorities as a', 'a.id', '=', 'r.authority_id')
            ->leftJoin('automatic_referrals as ar', 'ar.referral_id', '=', 'r.id')
            ->leftJoin('referral_receipts as rr', 'rr.referral_id', '=', 'r.id')
            ->leftJoin('users as receiver', 'receiver.id', '=', 'rr.acknowledged_by')
            ->whereIn('r.verification_id', $ids)->where('r.routed_by', $id)
            ->orderBy('r.routed_at')->get(['r.verification_id','r.authority_id','a.name','r.routed_at','ar.referral_id as auto_id',
                'rr.acknowledged_at', 'receiver.name as receiver_name'])
            ->groupBy('verification_id');

        foreach ($cases as $case) {
            $case->sent = $past->get($case->id, collect());
            $case->available = $options->get($case->id, collect())
                ->whereNotIn('id', $case->sent->pluck('authority_id')->all());
        }

        /** @var \Illuminate\View\View $view */
        $view = view('routing.incident-list', $filters + [
            'board' => false, 'groups' => $cases->groupBy('incident_id'),
        ]);
        return response($request->header('X-DMEAS-Panel') === 'list' ? $view->fragment('list') : $view->render())
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $verification)
    {
        Gate::authorize('reviewAny', Incident::class);
        $input = $request->validate([
            'authority_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $id = (int) $request->user()->getKey();
        $target = (int) $input['authority_id'];

        $incident = VerificationRouting::cases($id)->where('v.id',$verification)->value('i.id');
        abort_unless($incident,404);
        try {
            $created = DB::transaction(function () use ($id, $verification, $target, $input, $incident) {
                ResponseProgress::touch($incident);
                $officer = User::whereKey($id)->sharedLock()->first();
                abort_unless($officer && $officer->isReviewOfficer(), 403);
                $case = VerificationRouting::cases($id)->where('v.id', $verification)->sharedLock()->first(['v.id','s.status']);
                abort_unless($case, 404);

                if (DB::table('referrals')->where('verification_id', $case->id)->where('authority_id', $target)->exists()) {
                    return false;
                }

                // Never trust a district, category, officer or decision supplied by the browser.
                $match = VerificationRouting::matches($id)->where('v.id', $case->id)->where('a.id', $target)
                    ->where('a.version', $input['version'])->sharedLock()->first(['a.id']);
                abort_unless($match && in_array($case->status, ResponseProgress::ROUTABLE, true), 409, 'Routing rules or report status changed.');

                DB::table('referrals')->insert([
                    'verification_id' => $case->id, 'authority_id' => $match->id,
                    'routed_by' => $id, 'routed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ]);

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // The unique verification and authority pair also protects simultaneous submissions.
            $created = false;
        }

        $message = $created ? 'Referral recorded. No team has been dispatched.' : 'This referral is already recorded.';
        if (!$request->expectsJson()) {
            return to_route('routing.index')->with('notice', $message);
        }
        return response()->json(['created' => $created, 'message' => $message], $created ? 201 : 200,
            ['Cache-Control' => 'private, no-store']);
    }
}