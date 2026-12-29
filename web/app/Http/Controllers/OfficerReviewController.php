<?php

namespace App\Http\Controllers;

use App\Models\District;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

// Pending reviews and the signed-in officer’s own read-only decision history.
class OfficerReviewController extends Controller
{
    private const PER_PAGE = 8;
    private const LEVELS = ['Low', 'Medium', 'High', 'Critical'];
    private const REFERENCE = '/\ADMEAS-[0-9A-Z]{26}\z/';
    private const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png',
        'image/webp' => 'webp', 'video/mp4' => 'mp4',
    ];
    private const HEADERS = [
        'Cache-Control' => 'no-store, private, max-age=0',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'X-Content-Type-Options' => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    private function localTime(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')
            ->setTimezone('Asia/Colombo')->format('d M Y, H:i');
    }

    // The decision belongs to the signed-in reviewer. This query never grants write access.
    private function history(User $officer): Builder
    {
        return Incident::query()
            ->join('verifications as v', 'v.incident_id', '=', 'incidents.id')
            ->where('v.officer_id', $officer->getKey())
            ->whereColumn('incidents.reporter_id', '<>', 'v.officer_id')
            ->whereIn('v.decision', ['Verified', 'Rejected']);
    }

    private function filter(Builder $query, array $data, bool $history): void
    {
        if (isset($data['district'])) {
            $query->where('incidents.district_id', $data['district']);
        }
        if (isset($data['severity'])) {
            if ($history) {
                $query->whereRaw(
                    'COALESCE(v.confirmed_severity, incidents.severity) = ?', [$data['severity']]
                );
            } else {
                $query->where('incidents.severity', $data['severity']);
            }
        }
        $text = trim($data['q'] ?? '');
        if ($text !== '') {
            $pattern = '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("incidents.title LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("incidents.reference LIKE ? ESCAPE '!'", [$pattern]));
        }
    }

    public function index(Request $request): Response
    {
        Gate::authorize('reviewAny', Incident::class);

        if (!$request->expectsJson()) {
            return response()->view('officer.review-queue', [
                'districts' => District::orderBy('name')->get(['id', 'name']),
                'levels' => self::LEVELS,
            ], 200, self::HEADERS);
        }

        $data = $request->validate([
            'tab' => ['sometimes', 'string', Rule::in(['Pending', 'Verified', 'Rejected'])],
            'q' => ['nullable', 'string', 'max:150'],
            'district' => ['nullable', 'integer', 'min:1', 'exists:districts,id'],
            'severity' => ['nullable', 'string', Rule::in(self::LEVELS)],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'watch' => ['nullable', 'string', 'regex:'.self::REFERENCE],
            'revision' => ['sometimes', 'integer', 'min:1'],
        ]);

        $officer = $request->user();
        $tab = $data['tab'] ?? 'Pending';
        $archived = $tab !== 'Pending';
        $queue = Incident::pendingReviewFor($officer);
        $history = $this->history($officer);
        $this->filter($queue, $data, false);
        $this->filter($history, $data, true);

        $totals = (clone $history)->selectRaw('v.decision, COUNT(*) AS entries')
            ->groupBy('v.decision')->pluck('entries', 'decision');
        $counts = [
            'Pending' => (clone $queue)->count(),
            'Verified' => (int) ($totals['Verified'] ?? 0),
            'Rejected' => (int) ($totals['Rejected'] ?? 0),
        ];
        $count = $counts[$tab];
        $last = max(1, (int) ceil($count / self::PER_PAGE));
        $page = min((int) ($data['page'] ?? 1), $last);

        $query = $archived ? $history->where('v.decision', $tab) : $queue;
        $query->select('incidents.id', 'incidents.reference', 'incidents.title', 'incidents.severity',
            'incidents.district_id', 'incidents.category_id', 'incidents.reported_at');
        if ($archived) {
            $query->addSelect('v.revision', 'v.decided_at', 'v.confirmed_severity', 'v.radius_m')
                ->orderByDesc('v.decided_at')->orderByDesc('v.id');
        } else {
            $query->orderByDesc('incidents.reported_at')->orderByDesc('incidents.id');
        }
        $rows = $query->with(['district:id,name', 'category:id,name'])->withCount('media')
            ->forPage($page, self::PER_PAGE)->get();

        // Check any open dialog independently of filters, ordering and pagination.
        $accessible = null;
        if (isset($data['watch'])) {
            $accessible = $archived
                ? $this->history($officer)->where('incidents.reference', $data['watch'])
                    ->where('v.decision', $tab)->where('v.revision', $data['revision'] ?? 0)->exists()
                : Incident::pendingReviewFor($officer)->where('reference', $data['watch'])->exists();
        }

        return response()->json([
            'tab' => $tab, 'counts' => $counts, 'total' => $count, 'page' => $page, 'pages' => $last,
            'pending' => $archived ? null : $accessible, 'accessible' => $accessible,
            'reports' => $rows->map(function (Incident $report) use ($archived) {
                $params = ['reference' => $report->reference];
                if ($archived) {
                    $params['revision'] = (int) $report->revision;
                }
                return [
                    'reference' => $report->reference,
                    'title' => $report->title,
                    'district' => $report->district->name,
                    'category' => $report->category->name,
                    'severity' => $archived ? ($report->confirmed_severity ?? $report->severity) : $report->severity,
                    'reported' => $this->localTime($report->getRawOriginal('reported_at')),
                    'decided' => $archived ? $this->localTime($report->decided_at) : null,
                    'radius_m' => $archived && $report->radius_m !== null ? (int) $report->radius_m : null,
                    'files' => (int) $report->media_count,
                    'url' => route('officer.reviews.show', $params),
                ];
            }),
        ], 200, self::HEADERS);
    }

    private function readable(Request $request, string $reference): Incident
    {
        Gate::authorize('reviewAny', Incident::class);
        abort_unless(preg_match(self::REFERENCE, $reference) === 1, 404);

        if ($request->has('revision')) {
            $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
            return $this->history($request->user())
                ->where('incidents.reference', $reference)
                ->where('v.revision', $data['revision'])
                ->select('incidents.*', 'v.revision', 'v.decision', 'v.decided_at',
                    'v.confirmed_severity', 'v.radius_m', 'v.reason')
                ->firstOrFail();
        }

        $report = Incident::pendingReviewFor($request->user())
            ->where('reference', $reference)->firstOrFail();
        Gate::authorize('review', $report);

        return $report;
    }

    public function show(Request $request, string $reference): Response
    {
        $report = $this->readable($request, $reference);
        $files = $report->media()->whereIn('mime_type', array_keys(self::TYPES))
            ->orderBy('id')->get(['id', 'mime_type']);

        $review = null;
        $params = ['reference' => $reference];
        if ($request->has('revision')) {
            $params['revision'] = (int) $report->revision;
            $review = [
                'decision' => $report->decision,
                'revision' => (int) $report->revision,
                'decided' => $this->localTime($report->decided_at),
                'confirmed_severity' => $report->confirmed_severity,
                'radius_m' => $report->radius_m === null ? null : (int) $report->radius_m,
                'reason' => $report->decision === 'Rejected' ? $report->reason : null,
            ];
        }

        return response()->json([
            'review' => $review,
            'reference' => $report->reference, 'title' => $report->title,
            'category' => $report->category->name, 'district' => $report->district->name,
            'description' => $report->description, 'severity' => $report->severity,
            'latitude' => $report->latitude, 'longitude' => $report->longitude,
            'landmark' => $report->landmark,
            'occurred' => $this->localTime($report->getRawOriginal('occurred_at')),
            'reported' => $this->localTime($report->getRawOriginal('reported_at')),
            'media' => $files->map(fn ($file) => [
                'url' => route('officer.reviews.evidence', $params + ['media' => $file->id]),
                'video' => $file->mime_type === 'video/mp4',
                'format' => strtoupper(self::TYPES[$file->mime_type]),
            ]),
        ], 200, self::HEADERS);
    }


    public function evidence(Request $request, string $reference, string $media): Response
    {
        $report = $this->readable($request, $reference);
        $file = $report->media()->whereKey($media)->firstOrFail();
        $extension = self::TYPES[$file->mime_type] ?? null;
        abort_if($extension === null, 404);

        // Support both the original UUID keys and the per-report private folders.
        $kind = $file->mime_type === 'video/mp4' ? 'video' : 'photo';
        $legacy = '[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}';
        $current = preg_quote($reference, '~').'/[0-9]{2}-'.$kind;
        $key = $file->storage_key;
        abort_unless(preg_match('~\Aincident-evidence/(?:'.$legacy.'|'.$current.')\.'.$extension.'\z~', $key) === 1, 404);

        $disk = Storage::disk('local');
        $root = realpath($disk->path('incident-evidence'));
        $path = realpath($disk->path($key));
        abort_unless($root !== false && $path !== false
            && str_starts_with($path, $root.DIRECTORY_SEPARATOR)
            && is_file($path) && is_readable($path), 404);
        $digest = hash_file('sha256', $path);
        abort_unless($digest !== false && hash_equals($file->sha256, $digest), 409);

        $response = new BinaryFileResponse($path, 200, self::HEADERS + ['Content-Type' => $file->mime_type], false);
        $response->setContentDisposition('inline', $kind.'-'.$file->id.'.'.$extension);

        return $response;
    }
}
