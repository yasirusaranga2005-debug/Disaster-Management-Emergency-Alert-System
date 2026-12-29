<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\StatusEvent;
use App\Models\User;
use App\Models\Verification;
use App\Services\VerificationRouting;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class OfficerDecisionController extends Controller
{
    // Original submissions only. Later corrections need a separate revision workflow.
    private const CONFLICT = 'This report is no longer awaiting a decision.';

    public function __invoke(Request $request, string $reference): JsonResponse
    {
        Gate::authorize('reviewAny', Incident::class);
        abort_unless(preg_match('/\ADMEAS-[0-9A-Z]{26}\z/', $reference) === 1, 404);
        abort_unless($request->isJson(), 415);

        $data = validator($request->json()->all(), [
            'decision' => ['bail', 'required', 'string', Rule::in(['Verified', 'Rejected'])],
            'confirmed_severity' => [
                'bail', 'required_if:decision,Verified', 'missing_if:decision,Rejected',
                'string', Rule::in(['Low', 'Medium', 'High', 'Critical']),
            ],
            'radius_m' => [
                'bail', 'required_if:decision,Verified', 'missing_if:decision,Rejected',
                'integer:strict', 'between:1,100000',
            ],
            'location_checked' => [
                'bail', 'required_if:decision,Verified', 'missing_if:decision,Rejected',
                'accepted_if:decision,Verified',
            ],
            'reason' => [
                'bail', 'required_if:decision,Rejected', 'missing_if:decision,Verified',
                'string', 'max:1000', 'regex:/[^\s\p{C}\p{Z}]/u',
            ],
        ], [
            'radius_m.between' => 'Enter a radius from 1 to 100,000 metres.',
            'location_checked.accepted_if' => 'Check the district, map pin and affected area first.',
            'reason.regex' => 'Enter a rejection reason.',
        ])->validate();

        $userId = $request->user()->getKey();

        try {
            $count = DB::transaction(function () use ($reference, $userId, $data): int {
                // Check the current account and report again inside the transaction.
                $officer = User::whereKey($userId)->sharedLock()->first();
                abort_unless($officer, 403);
                $report = Incident::where('reference', $reference)->sharedLock()->firstOrFail();
                $gate = Gate::forUser($officer);
                $gate->authorize('reviewAny', Incident::class);
                abort_if((int) $report->reporter_id === (int) $userId, 404);
                abort_unless($gate->allows('review', $report), 409, self::CONFLICT);

                $last = $report->statusEvents()->reorder('sequence_no', 'desc')->first();
                abort_unless($last?->status === 'Reported', 409, self::CONFLICT);

                // The two unique keys protect against simultaneous decisions and stale writes.
                $time = now('UTC');
                $decision = new Verification();
                $decision->officer()->associate($officer);
                $decision->revision = 1;
                $decision->decision = $data['decision'];
                $decision->confirmed_severity = $data['confirmed_severity'] ?? null;
                $decision->radius_m = $data['radius_m'] ?? null;
                $decision->reason = isset($data['reason']) ? trim($data['reason']) : null;
                $decision->decided_at = $time;

                if (!$report->verifications()->save($decision)) {
                    throw new \RuntimeException('The decision could not be saved.');
                }

                // Keep internal rejection reasons out of the reporter's timeline.
                $event = new StatusEvent();
                $event->actor()->associate($officer);
                $event->status = $decision->decision;
                $event->sequence_no = $last->sequence_no + 1;
                $event->recorded_at = $time;

                if (!$report->statusEvents()->save($event)) {
                    throw new \RuntimeException('The new status could not be recorded.');
                }

                \App\Services\LiveUpdates::after('decision', (int)$decision->id);
                return $decision->decision === 'Verified'
                    ? VerificationRouting::record($report, $decision)
                    : 0;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409, self::CONFLICT);
        }

        return response()->json([
            'reference' => $reference,
            'status' => $data['decision'],
        ], 201, [
            'Cache-Control' => 'private, no-store',
            'X-DMEAS-Referral-Count' => (string) $count,
        ]);
    }
}
