@extends('routing.panel')
@section('title', $board ? 'Team assignments' : 'Authority routing')
@section('intro', $board
    ? 'Open an incident to manage its teams and update the reporter. Times are local to Sri Lanka.'
    : 'Match verified reports to authorities. Recording an internal referral sends no external message or alert.')
@section('workspace')
@if($board)
    <link rel="stylesheet" href="{{ asset('dmeas-response.css') }}">
@endif
<link rel="stylesheet" href="{{ asset('dmeas-incidents.css') }}">
<div class="ir">
    <div class="row ir-heading">
        <h2>{{ $board ? 'My referrals' : 'Verified by me' }}</h2>
        <div class="row">
            @if($board)
                <a class="action" href="{{ route('routing.index') }}">Authority routing</a>
            @else
                <a class="action" href="{{ route('routing.assignments') }}">Team assignments</a>
                <a href="{{ route('officer.reviews.index') }}">Review reports</a>
            @endif
        </div>
    </div>
    {{-- Keep the input outside the five-second fragment so typing is never interrupted. --}}
    <form role="search" class="ir-search" action="{{ request()->url() }}" method="get">
        <input type="hidden" name="scope" value="{{ $scope }}">
        <label for="ir-query">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/>
            </svg>
            <input id="ir-query" type="search" name="q" value="{{ $q }}" maxlength="150"
                   aria-label="Search by title, reference, district or disaster type" placeholder="Find an incident">
        </label>
        <button type="submit">Search</button>
        @if($q !== '')
            <a href="{{ request()->url() }}?scope={{ $scope }}">Clear search</a>
        @endif
    </form>
    <p class="ir-help hint">Search by title, reference, district or disaster type.</p>
    <div id="ar-list">
        @fragment('list')
        @php
            $local = fn ($time) => \Carbon\CarbonImmutable::parse($time, 'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i');
        @endphp
        <div id="ar-content">
            <div class="row ir-sort">
                <div role="group" aria-label="Incident filters" class="ir-filters">
                    @foreach($counts as $name => $count)
                        <a id="ir-scope-{{ $name }}" href="{{ request()->url() }}?{{ http_build_query(['scope' => $name, 'q' => $q]) }}"
                           @if($name === $scope) aria-current="page" @endif>{{ ucfirst($name) }} <span>{{ $count }}</span></a>
                    @endforeach
                </div>
                <span class="hint">{{ $scope === 'all' ? 'Open first · ' : '' }}Newest verified first</span>
            </div>
            @foreach($pager as $item)
                @php
                    $rows = $groups->get($item->incident_id);
                    if (!$rows || $rows->isEmpty()) continue;
                    $case = $rows->first();
                    $stage = $board ? $case->situation : $case->status;
                    $closed = $stage === 'Closed';
                    $severity = $case->confirmed_severity;
                    $attention = false;
                    if ($board) {
                        $jobs = $rows->pluck('history')->collapse();
                        $active = $jobs->whereNull('released_at');
                        $released = $jobs->count() - $active->count();
                        $info = $rows->count() === 1 ? $case->authority : $rows->count().' authorities';
                        if ($closed) {
                            $state = $released ? $released.' released '.($released === 1 ? 'assignment' : 'assignments') : 'No assignments';
                        } elseif ($active->isNotEmpty()) {
                            $state = $active->count() === 1
                                ? $active->first()->name.' · '.$active->first()->progress
                                : $active->count().' active teams';
                        } else {
                            $state = 'No active team';
                            $attention = $stage !== 'Situation Under Control';
                        }
                    } else {
                        $available = $case->available->count();
                        $sent = $case->sent->count();
                        $attention = !$available && !$sent && !$closed;
                        $state = $available ? ($sent ? 'More matches' : 'Ready to refer')
                            : ($sent ? 'Referred' : ($closed ? 'History' : 'Needs review'));
                        $info = match (true) {
                            $available > 0 => $available === 1 ? $case->available->first()->name : $available.' available authorities',
                            $sent > 0 => $sent === 1 ? $case->sent->first()->name : $sent.' recorded referrals',
                            default => 'No matching authority',
                        };
                    }
                @endphp
                @if($scope === 'all' && $closed && ($loop->first || $pager->items()[$loop->index - 1]->stage !== 'Closed'))
                    <h3 class="ir-divider">Closed incidents</h3>
                @endif
                <details id="ir-incident-{{ $item->incident_id }}" class="ir-item {{ $closed ? 'ir-closed' : ($attention ? 'ir-warn' : '') }}">
                    <summary id="ir-toggle-{{ $item->incident_id }}" class="ir-summary">
                        <span class="ir-id">
                            <span class="ir-meta">
                                <span class="ir-severity ir-{{ strtolower((string) $severity) }}">{{ $severity }} severity</span>
                                <span>{{ $case->category }} · {{ $case->district }}</span>
                            </span>
                            <strong class="ir-title">{{ $case->title }}</strong>
                            <span class="ref">{{ $case->reference }}</span>
                        </span>
                        <span class="ir-right">
                            <span class="ir-stage">{{ $stage }}</span>
                            <span class="hint">Verified {{ $local($item->verified_at) }}</span>
                        </span>
                        <span class="ir-line">
                            <span class="ir-outcome">{{ $state }}</span>
                            <span class="hint">{{ $info }}</span>
                            <span class="ir-open">
                                <span class="ir-more">{{ $closed ? 'View history' : 'View details' }}</span>
                                <span class="ir-less">Hide details</span>
                                <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m4 7 6 6 6-6"/></svg>
                            </span>
                        </span>
                    </summary>
                    <div class="ir-detail">
                        @if($board)
                            @include('teams.assignments')
                        @else
                            @include('routing.referrals')
                        @endif
                    </div>
                </details>
            @endforeach
            @if($pager->isEmpty())
                <div class="panel pad">
                    <strong>{{ $q !== '' ? 'No incidents match this search.' : 'No incidents in this view.' }}</strong>
                    @if($q !== '' || $scope !== 'all')
                        <a href="{{ request()->url() }}">Show all incidents</a>
                    @elseif($board)
                        <a href="{{ route('routing.index') }}">Open authority routing</a>
                    @endif
                </div>
            @endif
            @if($pager->hasPages())
                <div class="row ir-pages">
                    @if($pager->previousPageUrl())<a class="action" href="{{ $pager->previousPageUrl() }}">Previous</a>@endif
                    <span>Page {{ $pager->currentPage() }} of {{ $pager->lastPage() }}</span>
                    @if($pager->hasMorePages())<a class="action" href="{{ $pager->nextPageUrl() }}">Next</a>@endif
                </div>
            @endif
        </div>
        @endfragment
    </div>
</div>
@endsection