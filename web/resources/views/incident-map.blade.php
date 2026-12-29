@extends('auth.layout')
@section('title', 'Incident map')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-map.css') }}">
<div class="im" id="im" data-directory="{{ route('routing.resources') }}" data-feed="{{ route('routing.map.updates') }}" data-snapshot="{{ json_encode($snapshot, JSON_THROW_ON_ERROR) }}">
    <div class="im-row im-header">
        <div>
            <h1>Incident map</h1>
            <p>Open incidents with verified areas across Sri Lanka. Times shown in Sri Lanka time.</p>
        </div>
        <div id="im-sync" hidden></div>
    </div>
    <div id="im-warning" class="im-warning" role="alert" hidden></div>
    <div id="im-basic">
        <p>Enable JavaScript for the map and filters. Reload for the latest list.</p>
        @forelse($snapshot['zones'] as $zone)
            <article class="im-panel im-pad">
                <h2>{{ $zone['category'] }} in {{ $zone['district'] }}</h2>
                <p>{{ $zone['severity'] }} severity · {{ $zone['status'] }} · {{ number_format($zone['radius']) }} m radius</p>
                <p>{{ $zone['reference'] }} · {{ $zone['updated'] }}</p>
            </article>
        @empty
            <p>No open incidents with verified areas.</p>
        @endforelse
    </div>
    <div id="im-body" hidden>
        <div class="im-filters">
            <label for="im-search">Search incidents
                <input id="im-search" type="search" placeholder="Reference, type or district" maxlength="150" autocomplete="off">
            </label>
            <label for="im-district">District
                <select id="im-district"><option value="">All districts</option></select>
            </label>
            <label for="im-severity">Severity
                <select id="im-severity">
                    <option value="">All levels</option>
                    @foreach(['Critical','High','Medium','Low'] as $level)
                        <option>{{ $level }}</option>
                    @endforeach
                </select>
            </label>
            <button type="button" class="im-light" id="im-clear">Clear filters</button>
        </div>
        <div class="im-layout">
            <div class="im-panel im-side">
                <div class="im-row im-pad"><h2>Open incidents <span id="im-count"></span></h2><small>Latest update first</small></div>
                <div id="im-list" role="group" aria-label="Choose an incident"></div>
            </div>
            <div class="im-panel im-stage">
                <div class="im-row im-strip">
                    <h2>Affected areas</h2>
                    <button type="button" class="im-light" id="im-fit" hidden>Fit results</button>
                </div>
                <div id="im-invite">
                    <svg aria-hidden="true" width="124" height="86" viewBox="0 0 124 86" fill="none" stroke-width="2">
                        <path d="M8 30L42 19L81 30L116 19V69L81 81L42 70L8 81Z" fill="#fff" stroke="#8bb8c4"/>
                        <path d="M42 19V70M81 30V81" stroke="#8bb8c4"/>
                        <path d="M12 60L41 38L78 65L112 41M24 28L62 61L106 68" stroke="#bddbcf" stroke-width="5"/>
                        <ellipse cx="62" cy="55" rx="28" ry="13" fill="#3299b6" fill-opacity=".21" stroke="#267495"/>
                        <path d="M62 55S43 33 43 22A19 19 0 0 1 81 22C81 33 62 55 62 55Z" fill="#1e5279" stroke="#fff"/>
                        <circle cx="62" cy="22" r="7" fill="#ffca76"/>
                    </svg>
                    <button type="button" id="im-open">Show map</button>
                    <p id="im-service">Loads Leaflet from jsDelivr and area tiles from OpenStreetMap. No device location needed.</p>
                </div>
                <div id="im-canvas" role="region" aria-label="Verified incident areas. The incident list has the same details." hidden></div>
                <div id="im-tiles" class="im-warning" role="status" hidden>
                    <span>Map tiles unavailable. Use the incident list.</span>
                    <button type="button" id="im-retry" class="im-light">Retry tiles</button>
                </div>
                <div class="im-key" id="im-key" hidden>
                    <span><i></i>Zone</span><span><i></i>Selected area</span>
                    <span>Numbers match the list</span>
                </div>
                <div id="im-detail" class="im-pad" aria-live="polite" aria-atomic="true"></div>
                <div class="im-foot" id="im-precision"></div>
            </div>
        </div>
    </div>
</div>
<script src="{{ asset('dmeas-map.js').'?v=47' }}" defer></script>
@endsection
