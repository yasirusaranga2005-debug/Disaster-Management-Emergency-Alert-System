<?php

namespace App\Http\Controllers;

use App\Services\LocalAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LocalAlertController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];
    private const SIZE = 6;

    private function civilian(Request $request): int
    {
        $user = $request->user();
        abort_unless($user->active && $user->hasVerifiedEmail() && $user->role?->code === 'civilian', 403);
        return (int) $user->getKey();
    }

    private function settings(int $user): array
    {
        $until = DB::table('alert_locations')->where('user_id', $user)
            ->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'))->value('expires_at');
        return [
            'until' => $until ? CarbonImmutable::parse($until, 'UTC')->setTimezone('Asia/Colombo')
                ->format('d M Y, H:i') : null,
        ];
    }

    private function page(Request $request, int $user): array
    {
        $data = validator($request->query(), [
            'box' => ['sometimes', 'string', Rule::in(['all', 'unread', 'closed'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ])->validate();
        $box = $data['box'] ?? 'all';
        $feed = LocalAlerts::feed($user)->whereNotIn('i.reference', \App\Services\ExampleReview::hidden());
        $stats = (clone $feed)->selectRaw("COUNT(*) AS amount,
            SUM(CASE WHEN a.read_sequence < s.sequence_no THEN 1 ELSE 0 END) AS unread_count,
            SUM(CASE WHEN s.status = 'Closed' THEN 1 ELSE 0 END) AS closed_count")->first();
        $counts = ['all' => (int) $stats->amount, 'unread' => (int) $stats->unread_count,
            'closed' => (int) $stats->closed_count];
        $pages = max(1, (int) ceil($counts[$box] / self::SIZE));
        $page = min((int) ($data['page'] ?? 1), $pages);
        $rows = $feed->when($box === 'unread', fn ($q) => $q->whereColumn('a.read_sequence', '<', 's.sequence_no'))
            ->when($box === 'closed', fn ($q) => $q->where('s.status', 'Closed'))
            ->orderByDesc('s.recorded_at')->orderByDesc('s.id')->forPage($page, self::SIZE)
            ->get(['a.verification_id', 'a.read_sequence', 'v.confirmed_severity', 'v.radius_m',
                'd.name as district', \App\Services\ReportLabel::category(), 'i.reference', 'i.id as incident_id',
                's.status', 's.recorded_at', 's.sequence_no']);
        // Omit internal notes, evidence, reporter details, the private pin and team history.
        $events = DB::table('status_events')->whereIn('incident_id', $rows->pluck('incident_id'))
            ->where('sequence_no', '>', 1)->orderBy('sequence_no')
            ->get(['incident_id', 'status', 'recorded_at', 'sequence_no'])->groupBy('incident_id');
        foreach ($rows as $row) {
            $row->events = $events->get($row->incident_id, collect())->where('sequence_no', '<=', $row->sequence_no);
        }
        return compact('box', 'counts', 'rows', 'page', 'pages');
    }

    public function index(Request $request)
    {
        $user = $this->civilian($request);
        return response()->view('alerts.index', $this->page($request, $user) + $this->settings($user), 200, self::HEADERS);
    }

    public function updates(Request $request)
    {
        $user = $this->civilian($request);
        $data = ['viewer' => (string) $user] + $this->settings($user);
        if ($request->query('panel') === 'list') {
            $page = $this->page($request, $user);
            $data['unread'] = $page['counts']['unread'];
            $data['html'] = view('alerts.list', $page)->render();
        } else {
            $unread = LocalAlerts::feed($user)->whereColumn('a.read_sequence', '<', 's.sequence_no');
            $data['unread'] = (clone $unread)->count();
            $data['latest'] = $data['unread'] ? $unread->orderByDesc('s.recorded_at')->orderByDesc('s.id')
                ->first([\App\Services\ReportLabel::category(), 'd.name as district', 's.status', 'v.confirmed_severity as severity']) : null;
        }
        return response()->json($data, 200, self::HEADERS);
    }

    public function save(Request $request)
    {
        $user = $this->civilian($request);
        $validator = validator($request->post(), [
            'latitude' => ['bail', 'required', 'numeric', 'decimal:0,6', 'between:-90,90'],
            'longitude' => ['bail', 'required', 'numeric', 'decimal:0,6', 'between:-180,180'],
            'consent' => ['required', 'accepted'],
        ]);
        if ($validator->fails()) {
            if ($request->expectsJson()) {
                return response()->json(['errors' => $validator->errors()], 422, self::HEADERS);
            }
            // Avoid flashing coordinates to the session.
            return to_route('alerts.index')->withErrors($validator);
        }
        $point = $validator->validated();
        $now = CarbonImmutable::now('UTC');
        DB::table('alert_locations')->upsert([[
            'user_id' => $user,
            'latitude' => $point['latitude'], 'longitude' => $point['longitude'],
            'selected_at' => $now->format('Y-m-d H:i:s.u'),
            'expires_at' => $now->addHour()->format('Y-m-d H:i:s.u'),
        ]], ['user_id'], ['latitude', 'longitude', 'selected_at', 'expires_at']);
        return to_route('alerts.index')->with('notice', 'Location saved for one hour. Only new verifications will match.');
    }

    public function stop(Request $request)
    {
        $user = $this->civilian($request);
        DB::table('alert_locations')->where('user_id', $user)->delete();
        return to_route('alerts.index')->with('notice', 'Location removed. You can still follow earlier incidents.');
    }

    public function read(Request $request, string $verification)
    {
        $user = $this->civilian($request);
        $data = $request->validate([
            'sequence' => ['required', 'integer', 'min:2'],
            'box' => ['sometimes', 'string', 'in:all,unread,closed'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);
        $item = LocalAlerts::feed($user)->where('a.verification_id', $verification)->first(['s.sequence_no']);
        abort_unless($item, 404);
        $seen = (int) $data['sequence'];
        abort_if($seen > $item->sequence_no, 409);
        // A delayed click must never hide a newer update or decrease the read position.
        DB::table('local_alerts')->where('user_id', $user)->where('verification_id', $verification)
            ->where('read_sequence', '<', $seen)->update(['read_sequence' => $seen]);
        \App\Services\LiveUpdates::after('alertRead', (int)$user);
        if ($request->expectsJson()) {
            return response()->json(['read' => true], 200, self::HEADERS);
        }
        return to_route('alerts.index', ['box' => $data['box'] ?? 'all', 'page' => $data['page'] ?? 1]);
    }
}