@extends('auth.layout')
@section('title', 'Team tracking')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-tracking.css') }}">
<div id="rt" data-role="{{ $role }}" data-viewer="{{ $viewer }}" data-token="{{ csrf_token() }}"
     data-feed="{{ route('routing.tracking.updates') }}" data-base="{{ route('routing.tracking') }}">
    <div class="rt-row rt-header">
        <div>
            <h1>Team tracking</h1>
            <p>{{ $role === 'officer' ? 'Follow active assignments and review updates for the civilian map.' : 'Share your position with the assigning officer for your current assignment.' }}</p>
        </div>
        <div class="rt-row"><small id="rt-sync">Checking assignments…</small><button id="rt-retry" class="alt">Refresh</button></div>
    </div>
    <noscript>Enable JavaScript for tracking. No location has been requested.</noscript>
    <div id="rt-warning" role="alert" hidden></div>
    <div id="rt-empty" class="rt-box rt-pad" hidden></div>
    <div id="rt-board" hidden>
        <div class="rt-row rt-filters">
            <div><label for="rt-ref">Assigned incident</label><select id="rt-ref"></select></div>
            <a id="rt-back" href="{{ route($role === 'officer' ? 'routing.assignments' : 'dashboard',
                $role === 'officer' ? [] : ['role'=>'responder']) }}">{{ $role === 'officer' ? 'Team assignments' : 'My dashboard' }} →</a>
        </div>
        <div class="rt-grid">
            <div>
                <div class="rt-box">
                    <div class="rt-row rt-pad"><h2>Active teams <span id="rt-total"></span></h2><small>Private</small></div>
                    <div id="rt-list"></div>
                </div>
                <div class="rt-box rt-pad" id="rt-controls">
                @if($role === 'officer')
                    <h2>Civilian map</h2>
                    <p id="rt-published"></p>
                    <label for="rt-service">Public service name</label>
                    <select id="rt-service">
                        @foreach($labels as $label)<option>{{ $label }}</option>@endforeach
                    </select>
                    <p class="rt-preview" id="rt-preview"></p>
                    <small>All verified civilians can see the service, progress and approval time. Team names and positions stay private. New steps require fresh approval.</small>
                    <div class="rt-buttons">
                        <button id="rt-publish">Review update</button>
                        <button id="rt-withdraw" class="alt" hidden>Withdraw</button>
                    </div>
                @else
                    <h2>Location sharing</h2>
                    <p id="rt-sharing"></p>
                    <div id="rt-input">
                        <label class="rt-check" for="rt-consent"><input type="checkbox" id="rt-consent">I agree to share my latest point with this assignment’s officer.</label>
                        <div class="rt-buttons"><button id="rt-live">Start sharing</button><button id="rt-once" class="alt">Send once</button></div>
                        @if($demo)
                        <details id="rt-samples">
                            <summary>Use a demo point</summary>
                            <label for="rt-sample">Simulated position</label>
                            <select id="rt-sample"><option value="0">1 · Starting point</option><option value="1">2 · Midpoint</option><option value="2">3 · Near incident</option></select>
                            <button class="alt" id="rt-demo">Send demo point</button>
                        </details>
                        @endif
                    </div>
                    <button id="rt-stop" class="rt-stop" hidden>Stop sharing</button>
                    <small>Device updates run about every 10 seconds for up to 15 minutes while this page is visible. Leaving stops collection. Restart it when you return. The last point expires after 90 seconds. Stop sharing removes it when confirmed.</small>
                @endif
                <div id="rt-note" role="status"></div>
                </div>
            </div>
            <div class="rt-box rt-mapbox">
                <div class="rt-row rt-pad">
                    <div><h2 id="rt-heading"></h2><small id="rt-code"></small></div>
                    <span id="rt-state"></span>
                </div>
                <div id="rt-plot"></div>
                <div id="rt-map" role="region" aria-label="Team and incident locations" hidden></div>
                <div class="rt-key">
                    <span>+ Incident centre</span><span>● Team position</span><span>Dashed ring · Area</span>
                </div>
                <div class="rt-pad">
                    <div class="rt-row">
                        <h2 id="rt-name"></h2><strong id="rt-range"></strong>
                    </div>
                    <div id="rt-fix"></div>
                    <p id="rt-target"></p>
                    <div class="rt-row rt-basemap">
                        <small id="rt-mapinfo">The diagram works locally. Street view loads Leaflet via jsDelivr and shares the viewed map area with OpenStreetMap.</small>
                        <button class="alt" id="rt-open">Show street map</button>
                        <button class="alt" id="rt-fit" hidden>Fit teams</button>
                    </div>
                </div>
            </div>
        </div>
        <p class="rt-foot">Sri Lanka time · Device readings and test points are labelled separately. It does not verify a vehicle’s position or change the incident status.</p>
    </div>
</div>
<script defer src="{{ asset('dmeas-tracking.js') }}"></script>
@endsection
