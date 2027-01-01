<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\StatusEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MyReportsController extends Controller
{
    private const PER_PAGE = 6;
    private const REFERENCE = '/\ADMEAS-[0-9A-Z]{26}\z/';
    private const TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png',
        'image/webp' => 'webp', 'video/mp4' => 'mp4',
    ];
    private const HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    private function reporter(Request $request): User
    {
        $user = $request->user();
        abort_unless($user?->active && in_array($user->role?->code, ['civilian', 'officer'], true), 403);

        return $user;
    }

    private function localTime(?string $utc): ?string
    {
        return $utc === null ? null : CarbonImmutable::parse($utc, 'UTC')
            ->setTimezone('Asia/Colombo')->format('d M Y, H:i');
    }

    private function history(Incident $report): array
    {
        // The model orders by sequence_no. The last entry is the current status.
        // Internal notes and actor details are not part of the reporter's timeline.
        return $report->statusEvents->map(fn (StatusEvent $event) => [
            'status' => $event->status,
            'at' => $this->localTime($event->getRawOriginal('recorded_at')),
        ])->values()->all();
    }

    public function index(Request $request): Response
    {
        $user = $this->reporter($request);
        $page = $user->reportedIncidents()
            ->whereNotIn('incidents.reference', \App\Services\ExampleReview::hidden())
            ->with([
                'category:id,name', 'district:id,name',
                'media' => fn ($query) => $query->select('id', 'incident_id', 'mime_type')->orderBy('id'),
                'statusEvents:id,incident_id,status,recorded_at,sequence_no',
            ])
            ->orderByDesc('reported_at')->orderByDesc('id')->paginate(self::PER_PAGE);

        if ($page->isEmpty() && $page->currentPage() > 1) {
            abort(404);
        }

        $reports = $page->getCollection()->map(fn (Incident $report) => [
            'reference' => $report->reference,
            'title' => $report->title,
            'description' => $report->description,
            'category' => $report->category->name,
            'district' => $report->district->name,
            'severity' => $report->severity,
            'landmark' => $report->landmark,
            'latitude' => $report->latitude,
            'longitude' => $report->longitude,
            'reported' => $this->localTime($report->getRawOriginal('reported_at')),
            'occurred' => $this->localTime($report->getRawOriginal('occurred_at')),
            'history' => $this->history($report),
            'media' => $report->media->map(fn ($file) => [
                'url' => route('my-reports.evidence', [$report->reference, $file->id]),
                'video' => $file->mime_type === 'video/mp4',
                'format' => strtoupper(self::TYPES[$file->mime_type] ?? 'unknown'),
            ]),
        ]);

        return response()->view('reports.my-reports', compact('reports', 'page'), 200, self::HEADERS);
    }

    public function status(Request $request): JsonResponse
    {
        $user = $this->reporter($request);
        $values = $request->validate([
            'refs' => ['required', 'array', 'list', 'min:1', 'max:'.self::PER_PAGE],
            'refs.*' => ['required', 'string', 'distinct:strict', 'regex:'.self::REFERENCE],
        ]);
        $reports = $user->reportedIncidents()->select('id', 'reference')
            ->whereIn('reference', $values['refs'])
            ->with('statusEvents:id,incident_id,status,recorded_at,sequence_no')->get();

        // Do not return a partial response after a change of account.
        abort_unless($reports->count() === count($values['refs']), 404);

        return response()->json(['reports' => $reports->mapWithKeys(
            fn (Incident $report) => [$report->reference => $this->history($report)]
        )], 200, self::HEADERS);
    }

    public function evidence(Request $request, string $reference, string $media): BinaryFileResponse
    {
        $user = $this->reporter($request);
        abort_unless(preg_match(self::REFERENCE, $reference) === 1, 404);
        $report = $user->reportedIncidents()->where('reference', $reference)->firstOrFail();
        $file = $report->media()->whereKey($media)->firstOrFail();

        $extension = self::TYPES[$file->mime_type] ?? null;
        abort_if($extension === null, 404);
        $kind = $file->mime_type === 'video/mp4' ? 'video' : 'photo';
        $legacy = '[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}';
        $current = preg_quote($reference, '~').'/[0-9]{2}-'.$kind;
        $key = $file->storage_key;
        abort_unless(preg_match('~\Aincident-evidence/(?:'.$legacy.'|'.$current.')\.'.$extension.'\z~', $key) === 1, 404);

        // The key comes from this report's media record, never from a request path.
        $disk = Storage::disk('local');
        $root = realpath($disk->path('incident-evidence'));
        $path = realpath($disk->path($key));
        abort_unless($root !== false && $path !== false
            && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path) && is_readable($path), 404);

        $digest = hash_file('sha256', $path);
        abort_unless($digest !== false && hash_equals($file->sha256, $digest), 409);

        // BinaryFileResponse supports seeking in MP4 files using HTTP range requests.
        $response = new BinaryFileResponse($path, 200, self::HEADERS + ['Content-Type' => $file->mime_type], false);
        $response->setContentDisposition('inline', $kind.'-'.$file->id.'.'.$extension);
        return $response;
    }
}
