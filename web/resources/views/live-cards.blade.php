@if($user->active && $user->hasVerifiedEmail())
@php
    $liveCards = match ($user->role->code) {
        'civilian' => [
            ['Unread local alerts', route('alerts.index'), 'bell'],
            ['My reports', route('my-reports.index'), 'file'],
            ['Unread announcements', route('routing.messages'), 'mail'],
        ],
        'officer' => [
            ['Awaiting review', route('officer.reviews.index'), 'file'],
            ['My active assignments', route('routing.assignments'), 'team'],
            ['Unread messages', route('routing.messages'), 'mail'],
        ],
        'responder' => [
            ['My assignments', '#team-inbox', 'team'],
            ['Unread messages', route('routing.messages'), 'mail'],
            ['Mapped incidents', route('routing.map'), 'map'],
        ],
        'admin' => [
            ['Active verified staff', route('dashboard', ['role'=>'admin','panel'=>'staff']), 'file'],
            ['Active assignments', route('routing.teams'), 'team'],
            ['Mapped incidents', route('routing.map'), 'map'],
        ],
        default => [],
    };
    $livePaths = [
        'bell' => 'M4 17h16l-2-3V9a6 6 0 0 0-12 0v5z M10 20q2 3 4 0',
        'file' => 'M5 3h14v18H5z M9 8h6M9 12h6M9 16h4',
        'mail' => 'M3 5h18v14H3z M3 6l9 7 9-7',
        'map' => 'M3 6l6-3 6 3 6-3v15l-6 3-6-3-6 3zM9 3v15M15 6v15',
        'team' => 'M3 20v-2a5 5 0 0 1 5-5h2a5 5 0 0 1 5 5v2 M9 4a3 3 0 1 0 0 6 3 3 0 1 0 0-6 M16 4a3 3 0 0 1 0 6 M17 13q4 1 4 6',
    ];
@endphp
@if($liveCards)
<link rel="stylesheet" href="{{ asset('dmeas-live.css') }}">
<div id="live-summary" data-url="{{ route('routing.live.summary', [], false) }}" hidden>
    <div class="ls-head">
        <strong>At a glance</strong>
        <span id="ls-state" role="status">Checking…</span>
    </div>
    <div class="ls-cards">
        @foreach($liveCards as [$label, $url, $icon])
        <a href="{{ $url }}">
            <svg width="22" height="22" aria-hidden="true" fill="none" viewBox="0 0 24 24"
                stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round">
                <path d="{{ $livePaths[$icon] }}"/>
            </svg>
            <span>{{ $label }}</span><b>—</b>
        </a>
        @endforeach
    </div>
</div>
@endif
@endif
