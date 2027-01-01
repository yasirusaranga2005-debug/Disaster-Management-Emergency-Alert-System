<?php

namespace App\Http\Controllers;

use App\Models\{Incident, User};
use App\Services\{IncidentCommunication, LocalAlerts, PrivateLive, ResponseProgress, TeamDispatch, VerifiedAreas};
use Illuminate\Http\Request;

final class LiveSummaryController extends Controller
{
    public function __invoke(Request $request, TeamDispatch $teams, IncidentCommunication $communications,
                             ResponseProgress $progress)
    {
        $user = $request->user('web');
        $id = (int) $user->getKey();
        $account = PrivateLive::identity($id, $request);
        abort_unless($account && $user->role?->code === $account['role'], 403);
        $role = $account['role'];
        $unread = fn () => $communications->visible($id, $role)->whereNull('x.read_at')->count();
        $counts = match ($role) {
            'civilian' => [
                LocalAlerts::feed($id)->whereColumn('a.read_sequence', '<', 's.sequence_no')->count(),
                Incident::where('reporter_id', $id)->whereNotIn('incidents.reference', \App\Services\ExampleReview::hidden())->count(), $unread(),
            ],
            'officer' => [
                Incident::pendingReviewFor($user)->count(),
                $teams->activeAssignments()->where('job.officer_id', $id)->count(), $unread(),
            ],
            'responder' => [
                $progress->currentJobs($id)->count(), $unread(), VerifiedAreas::openCount(),
            ],
            'admin' => [
                User::where('active', true)->whereNotNull('email_verified_at')
                    ->whereHas('role', fn ($q) => $q->whereIn('code', ['officer','responder']))->count(),
                $teams->activeAssignments()->count(), VerifiedAreas::openCount(),
            ],
        };
        $body = ['viewer' => 'private-'.$account['channel'], 'counts' => $counts];
        if ($request->query('overview') === '1') {
            $body['overview'] = VerifiedAreas::dashboardOverview();
        }
        return response()->json($body,
            200, ['Cache-Control'=>'private, no-store']);
    }
}
