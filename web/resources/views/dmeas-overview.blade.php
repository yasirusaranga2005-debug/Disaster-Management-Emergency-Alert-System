@php
    $dvUser = request()->user();
    $dvRole = $dvUser->role->code;
    $dvVerified = $dvUser->hasVerifiedEmail();
    if ($dvVerified) {
        [$dvPrimary, $dvLinks] = match ($dvRole) {
            'civilian' => [
                ['Report a disaster',route('reports.create'),'plus'],
                [
                    ['Find resources',route('routing.resources'),'hospital'],
                    ['Device alerts',route('alerts.index').'#bp','siren'],
                    ['Incident map',route('routing.map'),'map'],
                    ['My profile',route('routing.profile'),'person'],
                ]
            ],
            'officer' => [
                ['Review reports',route('officer.reviews.index'),'review'],
                [
                    ['Authority routing',route('routing.index'),'routing'],
                    ['Team assignments',route('routing.assignments'),'users'],
                    ['Team tracking',route('routing.tracking'),'track'],
                    ['Report a disaster',route('reports.create'),'plus'],
                ]
            ],
            'responder' => [
                ['Team tracking',route('routing.tracking'),'track'],
                [
                    ['My assignments','#team-inbox','users'],
                    ['Messages',route('routing.messages'),'chat'],
                    ['Find resources',route('routing.resources'),'hospital'],
                    ['My profile',route('routing.profile'),'person'],
                ]
            ],
            'admin' => [
                ['Invite staff',route('dashboard',['role'=>'admin','panel'=>'invite']),'plus'],
                [
                    ['Manage authorities',route('routing.authorities'),'building'],
                    ['Response teams',route('routing.teams'),'users'],
                    ['Analytics',route('routing.analytics'),'chart'],
                    ['System monitoring',route('routing.monitor'),'activity'],
                ]
            ],
        };
    }
@endphp
<link rel="stylesheet" href="{{ asset('dmeas-overview.css') }}">
<div id="dv-home" class="{{ $dvVerified ? 'dv-verified' : 'dv-contacts-only' }}" data-home-role="{{ $dvRole }}">
    @if($dvVerified)
        <div class="dv-top">
            <div>
                <h1>{{ $dvUser->role->name }} Dashboard</h1>
                <p><span>Welcome, {{ $dvUser->name }}</span> <span class="dv-account">@include('dmeas-symbol',['dvIcon'=>'ok']) Email verified</span></p>
            </div>
            <a class="dv-primary" href="{{ $dvPrimary[1] }}">@include('dmeas-symbol',['dvIcon'=>$dvPrimary[2]]) {{ $dvPrimary[0] }}</a>
        </div>
    @endif
    @include('dmeas-emergency')
    @if($dvVerified)
        <div id="dv-alerts"></div>
        <div id="dv-metrics"></div>
        <div class="dv-shortcuts" role="navigation" aria-label="Quick actions">
            @foreach($dvLinks as [$caption,$destination,$symbol])
                <a href="{{ $destination }}">@include('dmeas-symbol',['dvIcon'=>$symbol])<span>{{ $caption }}</span>@include('dmeas-symbol',['dvIcon'=>'up'])</a>
            @endforeach
        </div>
        <div class="dv-panels" id="dv-panels" data-map="{{ route('routing.map',[],false) }}" hidden>
            <div class="dv-panel">
                <div class="dv-heading">
                    <h2>Open incidents</h2>
                    <select aria-label="Filter incident counts by district" id="dv-region"><option value="">All districts</option></select>
                </div>
                <div class="dv-analysis">
                    <div class="dv-atlas">
                        @include('dmeas-island')
                        <div aria-hidden="true" class="dv-north">N<span></span></div>
                        <small class="dv-credit">Natural Earth</small>
                        <span class="dv-hint" hidden></span>
                    </div>
                    <div class="dv-mix">
                        <div aria-live="polite" aria-atomic="true">
                            <div id="dv-total">—</div>
                            <div id="dv-area-label">Across Sri Lanka</div>
                        </div>
                        <dl aria-label="Open incidents by severity">
                            @foreach(['Critical','High','Medium','Low'] as $dvLevel)
                            <div data-level="{{ $dvLevel }}">
                                <dt>{{ $dvLevel }}</dt>
                                <dd>—</dd>
                            </div>
                            @endforeach
                        </dl>
                        <button type="button" id="dv-reset" hidden>All districts</button>
                    </div>
                </div>
                <div class="dv-caption"><span>District counts only</span><a href="{{ route('routing.map') }}">Open incident map @include('dmeas-symbol',['dvIcon'=>'right'])</a></div>
            </div>
            <div class="dv-panel dv-updates">
                <div class="dv-heading"><h2>Recent updates</h2><small>@include('dmeas-symbol',['dvIcon'=>'clock']) Sri Lanka time</small></div>
                <div class="dv-context">Latest status of open incidents nationwide</div>
                <ol id="dv-timeline"></ol>
                <p id="dv-empty" role="status">Checking the incident map…</p>
                <div class="dv-note"><a href="{{ route('routing.resources') }}">Find emergency services @include('dmeas-symbol',['dvIcon'=>'right'])</a></div>
            </div>
        </div>
    @endif
</div>
<script src="{{ asset('dmeas-overview.js') }}" defer></script>
