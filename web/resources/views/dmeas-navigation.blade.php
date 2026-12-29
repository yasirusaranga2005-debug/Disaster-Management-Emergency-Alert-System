{{-- Included inside the signed-in header. Every link targets an existing page or panel. --}}
@php
    $dmUser = request()->user();
    $dmCode = $dmUser->role?->code;
    $dmCanReport = $dmUser->active && in_array($dmCode, ['civilian', 'officer'], true);
    $dmStaff = $dmCode === 'admin' && $dmUser->active && $dmUser->hasVerifiedEmail();
    $dmCurrent = request()->route()?->getName();
    $dmPanel = request()->query('panel');
    if ($dmStaff && $dmCurrent === 'dashboard' && in_array($dmPanel, ['staff', 'invite'], true)) {
        $dmCurrent = 'dashboard.'.$dmPanel;
    }
    $dmLinks = [
        ['Dashboard', 'Home', route('dashboard', ['role' => $dmCode]), 'dashboard', 'M3 10 12 3l9 7v11h-6v-8H9v8H3z'],
    ];
    if ($dmCanReport) {
        $dmLinks[] = ['Report a disaster', 'Report', route('reports.create'), 'reports.create', 'M4 4h16v16H4z M12 8v8M8 12h8'];
        $dmLinks[] = ['My reports', 'My reports', route('my-reports.index'), 'my-reports.index', 'M5 3h14v18H5z M8.5 8h7M8.5 12h7M8.5 16h4'];
    }
    if ($dmCode === 'officer' && $dmUser->can('reviewAny', \App\Models\Incident::class)) {
        $dmLinks[] = [
            'Review reports', 'Review', route('officer.reviews.index'),
            'officer.reviews.*', 'M5 4h14v17H5z M9 2h6v4H9z M8 13l3 3 5-6'
        ];
    }

        if ($dmUser->active && $dmUser->hasVerifiedEmail()) {
            $dmLinks[] = ['Resources', 'Aid', route('routing.resources'),
            'routing.resources*', 'M2 21H22 M5 21V4H19V21 M9 21V15H15V21 M12 6V12 M9 9H15'];
        $dmLinks[] = ['Incident map', 'Map', route('routing.map'),
            'routing.map', 'M3 6L9 3L15 6L21 3V18L15 21L9 18L3 21Z M9 3V18 M15 6V21'];
        if (in_array($dmCode, ['officer','responder'], true)) {
            $dmLinks[] = ['Team tracking', 'Track', route('routing.tracking'),
                'routing.tracking', 'M12 2V6M12 18V22M2 12H6M18 12H22M20 12a8 8 0 1 1-16 0a8 8 0 1 1 16 0M15 12a3 3 0 1 1-6 0a3 3 0 1 1 6 0'];
        }
        if ($dmCode === 'civilian') {
            $dmLinks[] = ['Local alerts', 'Alerts', route('alerts.index'),
                'alerts.*', 'M18 9a6 6 0 0 0-12 0c0 6-2 6-2 8h16c0-2-2-2-2-8M10 21h4'];
        }
        if ($dmCode === 'admin') {
            $dmLinks[] = ['Authorities', 'Agencies', route('routing.authorities'),
                'routing.authorities', 'M3 9L12 3L21 9Z M5 10V19 M10 10V19 M14 10V19 M19 10V19 M2 21H22'];

        } elseif ($dmCode === 'officer') {
            $dmLinks[] = ['Authority inbox', 'Inbox', route('routing.inbox'),
                'routing.inbox', 'M3 13L6 4H18L21 13V20H3Z M3 13H8L10 16H14L16 13H21'];

            $dmLinks[] = ['Authority routing', 'Routing', route('routing.index'),
                'routing.index', 'M5 18V9H19 M15 5L19 9L15 13 M5 13L10 18H19 M2 18a3 3 0 1 0 6 0a3 3 0 1 0-6 0'];
        }
    }

    if ($dmStaff) {
        $dmLinks[] = ['Response teams', 'Teams', route('routing.teams'),'routing.teams', 'M3 4h18v16H3z M7 9h10 M7 13h5 M14 15l2 2 4-5'];
        $dmLinks[] = ['Staff accounts', 'Staff', route('dashboard', ['role' => 'admin', 'panel' => 'staff']),
            'dashboard.staff', 'M15 20v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2M12 7a3.5 3.5 0 1 1-7 0 3.5 3.5 0 0 1 7 0M16 4a3.5 3.5 0 0 1 0 7m1 3a5 5 0 0 1 5 5v1'];
        $dmLinks[] = ['Invite staff', 'Invite', route('dashboard', ['role' => 'admin', 'panel' => 'invite']),
            'dashboard.invite', 'M16 21v-1a6 6 0 0 0-6-6H8a6 6 0 0 0-6 6v1M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M19 6v8m-4-4h8'];
    }
    $dmInitials = collect(preg_split('/\s+/u', trim($dmUser->name), -1, PREG_SPLIT_NO_EMPTY))
        ->take(2)->map(fn($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
@endphp
<a class="dm-skip" href="#dm-content">Skip to content</a>
@if($dmCode === 'civilian' && $dmUser->active && $dmUser->hasVerifiedEmail())
    @include('alerts.bell')
@endif
<details class="dm-user" id="dm-user">
    <summary aria-label="Account menu for {{ $dmUser->name }}">
        <span class="dm-avatar" aria-hidden="true">
            @if(\App\Services\ProfilePhoto::exists($dmUser))
                <img src="{{ route('routing.profile.photo') }}" alt="" style="display:block;width:100%;height:100%;border-radius:50%;object-fit:cover">
            @else
                {{ $dmInitials }}
            @endif
        </span>
        <span class="dm-user-label">{{ $dmUser->name }}<small>{{ $dmUser->role->name }}</small></span>
        <svg class="dm-caret" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
    </summary>
    <div class="dm-dropdown">
        <b>{{ $dmUser->name }}</b>
        <small>{{ $dmUser->role->name }}</small>
        <a href="{{ route('routing.profile') }}" style="display:flex;align-items:center;gap:10px;padding:10px 6px;margin:0 0 6px;font-weight:600;text-decoration:none">
            <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2"/></svg>
            My profile
        </a>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M10 3H4v18h6M9 12h12m-5-5 5 5-5 5"/></svg>
                Sign out
            </button>
        </form>
    </div>
</details>
@if(count($dmLinks) > 1)
    <nav aria-label="Main navigation" class="dm-nav">
        @foreach($dmLinks as [$dmText, $dmShort, $dmUrl, $dmRoute, $dmIcon])
            <a href="{{ $dmUrl }}" @if($dmRoute && \Illuminate\Support\Str::is($dmRoute, $dmCurrent)) aria-current="page" @endif>
                <svg width="21" height="21" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" fill="none" aria-hidden="true"><path d="{{ $dmIcon }}"/></svg>
                <span class="dm-full">{{ $dmText }}</span><span class="dm-short">{{ $dmShort }}</span>
            </a>
        @endforeach
        @include('communication.link')
        @include('analytics.link')
        @include('monitoring.link')
        @include('history.link')
        @include('catalogue.link')
        @include('mobile-navigation')
    </nav>
@endif
<script>
(() => {
    const menu = document.getElementById('dm-user');
    const closeOutside = e => { if (menu.open && !menu.contains(e.target)) menu.open = false; };
    document.addEventListener('click', closeOutside);
    document.addEventListener('focusin', closeOutside);
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && menu.open) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
})();
</script>
