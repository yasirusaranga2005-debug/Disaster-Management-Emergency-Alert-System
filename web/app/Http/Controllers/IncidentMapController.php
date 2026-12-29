<?php

namespace App\Http\Controllers;

use App\Services\VerifiedAreas;
use Illuminate\Http\Request;

class IncidentMapController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    private function snapshot(Request $request): array
    {
        $user = $request->user();
        abort_unless($user->active && $user->hasVerifiedEmail()
            && in_array($user->role?->code, ['civilian', 'officer', 'responder', 'admin'], true), 403);

        $result = VerifiedAreas::forDisplay(VerifiedAreas::current());
        if ($user->role->code === 'civilian') {
            $public = app(\App\Services\ResponseTracking::class)->approved(array_column($result['zones'],'reference'));
            foreach ($result['zones'] as &$area) {
                if (isset($public[$area['reference']])) $area['response'] = $public[$area['reference']];
            }
            unset($area);
        }
        return $result;
    }

    public function index(Request $request)
    {
        $snapshot = $this->snapshot($request);
        return response()->view('incident-map', compact('snapshot'), 200, self::HEADERS);
    }

    public function updates(Request $request)
    {
        return response()->json($this->snapshot($request), 200, self::HEADERS);
    }
}
