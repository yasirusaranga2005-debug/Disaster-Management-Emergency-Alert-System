<?php

namespace App\Http\Controllers;

use App\Models\DisasterCategory;
use App\Models\District;
use App\Models\Incident;
use App\Models\StatusEvent;
use App\Models\User;
use App\Services\ReportEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class IncidentController extends Controller
{
    private const SEVERITIES = ['Low', 'Medium', 'High', 'Critical'];

    private function reporter(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user?->active && in_array($user->role?->code, ['civilian', 'officer'], true),
            403
        );

        return $user;
    }

    public function create(Request $request)
    {
        $user = $this->reporter($request);

        // One server-issued reference per form. A retry reuses the same unique key.
        $reference = 'DMEAS-'.strtoupper((string) Str::ulid());

        return response()->view('reports.create', [
            'districts' => District::where('active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => DisasterCategory::where('active', true)->orderBy('name')->get(['id', 'name']),
            'severities' => self::SEVERITIES,
            'evidenceLimits' => ReportEvidence::limits(),
            'submissionToken' => Crypt::encryptString($user->getKey().'|'.$reference),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function referenceFor(User $user, string $token): string
    {
        try {
            $parts = explode('|', Crypt::decryptString($token), 2);
        } catch (DecryptException) {
            $parts = [];
        }

        if (count($parts) !== 2 || $parts[0] !== (string) $user->getKey()
            || !preg_match('/\ADMEAS-[0-9A-Z]{26}\z/', $parts[1])) {
            throw ValidationException::withMessages([
                'submission_token' => 'This form is no longer valid. Open a new report and try again.',
            ]);
        }

        return $parts[1];
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->reporter($request);
        abort_unless($request->expectsJson(), 406);

        $data = $request->validate([
            'submission_token' => ['required', 'string', 'max:1024'],
            'evidence_count' => ['required_with:evidence', 'integer', 'min:0', 'max:3'],
            'evidence' => ['sometimes', 'array', 'list', 'max:3'],
            'evidence.*' => ['bail', 'required', 'file', 'max:20480'],
            'title' => ['bail', 'required', 'string', 'max:150'],
            'category_id' => ['bail', 'required', 'integer', 'min:1'],
            'district_id' => ['bail', 'required', 'integer', 'min:1'],
            'severity' => ['bail', 'required', 'string', Rule::in(self::SEVERITIES)],
            'description' => ['bail', 'required', 'string', 'max:10000'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'latitude' => ['bail', 'required', 'numeric', 'decimal:0,6', 'between:-90,90'],
            'longitude' => ['bail', 'required', 'numeric', 'decimal:0,6', 'between:-180,180'],
            'occurred_at' => ['bail', 'nullable', 'string', 'date_format:Y-m-d\TH:i'],
        ], [
            'evidence.*.uploaded' => 'A file could not be uploaded. Check the file size and try again.',
            'evidence.*.file' => 'Select a valid photo or MP4.',
            'evidence.max' => 'Select at most three evidence files.',
            'evidence_count.required_with' => 'Select the evidence again and retry.',
        ]);

        $reference = $this->referenceFor($user, $data['submission_token']);
        $items = ReportEvidence::inspect($data['evidence'] ?? [], (int) ($data['evidence_count'] ?? 0));
        unset($data['submission_token'], $data['evidence'], $data['evidence_count']);

        if (isset($data['occurred_at'])) {
            $occurred = CarbonImmutable::createFromFormat(
                '!Y-m-d\TH:i', $data['occurred_at'], 'Asia/Colombo'
            )->utc();

            if ($occurred->year < 1000 || $occurred->isFuture()) {
                throw ValidationException::withMessages([
                    'occurred_at' => 'Enter a valid incident time in Sri Lanka. It cannot be in the future.',
                ]);
            }
            $data['occurred_at'] = $occurred;
        }

        $duplicate = false;
        $evidenceCount = count($items);
        try {
            DB::transaction(function () use ($user, $reference, $data, $items) {
                // Keep the selected lists active until the report transaction finishes.
                $district = District::whereKey($data['district_id'])->where('active', true)
                    ->sharedLock()->first(['id']);
                $category = DisasterCategory::whereKey($data['category_id'])->where('active', true)
                    ->sharedLock()->first(['id']);

                if (!$district || !$category) {
                    throw ValidationException::withMessages(array_filter([
                        'district_id' => !$district ? 'Select an available district.' : null,
                        'category_id' => !$category ? 'Select an available disaster type.' : null,
                    ]));
                }

                $time = now('UTC');
                $incident = new Incident($data);
                $incident->reference = $reference;
                $incident->reporter()->associate($user);
                $incident->reported_at = $time;
                if (!$incident->save()) {
                    throw new \RuntimeException('The incident could not be created.');
                }

                ReportEvidence::saveFor($incident, $items);

                $event = new StatusEvent();
                $event->actor()->associate($user);
                $event->sequence_no = 1;
                $event->status = 'Reported';
                $event->recorded_at = $time;
                \App\Services\LiveUpdates::after('reported', (int)$user->id);
                if (!$incident->statusEvents()->save($event)) {
                    throw new \RuntimeException('The first status could not be recorded.');
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Only acknowledge a repeat of this user's own completed transaction.
            $existing = $user->reportedIncidents()->where('reference', $reference)
                ->whereHas('statusEvents', fn ($q) => $q->where('sequence_no', 1)->where('status', 'Reported'))
                ->withCount('media')->first();

            if (!$existing) {
                throw $exception;
            }
            $evidenceCount = (int) $existing->media_count;
            $duplicate = true;
        }

        return response()->json([
            'reference' => $reference,
            'duplicate' => $duplicate,
            'evidence_count' => $evidenceCount,
        ], $duplicate ? 200 : 201)->header('Cache-Control', 'no-store, private');
    }
}
