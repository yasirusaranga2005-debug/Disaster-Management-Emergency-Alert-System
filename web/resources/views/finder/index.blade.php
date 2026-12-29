@extends('auth.layout')
@section('title', 'Emergency resources')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-finder.css').'?v=48' }}">
<div class="rf" id="rf" data-feed="{{ route('routing.resources.updates', ['areas' => 1]) }}" data-admin="{{ $admin ? 'yes' : 'no' }}"
     data-map-url="{{ route('routing.map') }}" data-zones="{{ json_encode($zones, JSON_THROW_ON_ERROR) }}"
     data-exact="{{ $exact ? 'yes' : 'no' }}" data-items="{{ json_encode($items,JSON_THROW_ON_ERROR) }}">
    <div class="rf-head">
        <div>
            <h1>Emergency resources</h1>
            <p>Find hospitals, police stations, fire services, shelters and supplies.</p>
        </div>
        @if($admin)<a class="rf-link" href="{{ route('routing.resources.manage') }}">Manage resources →</a>@endif
        <small id="rf-sync" hidden></small>
    </div>
    <link rel="stylesheet" href="{{ asset('dmeas-directory.css') }}">
    <div class="fp-note">Pins show approximate locations. Confirm access and availability with the facility. A listing does not dispatch a team.
        @if($local)<strong>Sample resources enabled.</strong>@endif
        <small>Selected location data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a> · ODbL</small>
    </div>
    <div id="rf-warning" role="alert" hidden></div>
    <div id="rf-basic" class="rf-box rf-pad">
        <p>Enable JavaScript for filters and maps. Reload to check for changes.</p>
        @forelse($items as $item)
            <h2>{{ $item['name'] }}</h2>
            <p>{{ $item['district'] }} · {{ $item['service'] ?? $item['kind'] }} · {{ $item['info'] }}</p>
            @if($item['affected'])<p class="rf-risk">Inside a mapped area · {{ implode(' · ', $item['affected']) }}</p>@endif
            @if($item['held'])<p>Route withheld for area review.</p>@endif
            <small>@unless($item['held']){{ $item['route']['name'] ?? 'No approved evacuation route' }} · @endunless Reviewed {{ $item['reviewed'] }} (Sri Lanka)</small>
        @empty
            <p>No active resources.</p>
        @endforelse
    </div>
    <div id="rf-body" hidden>
        <div id="rf-area" class="rf-box" hidden>
            <div class="rf-context">
                <div class="rf-context-top">
                    <label for="rf-zone">Incident focus</label>
                    <span id="rf-zone-count"></span>
                </div>
                <select id="rf-zone"></select>
                <div id="rf-area-info"></div>
            </div>
            <div class="rf-screen">
                <div class="rf-row">
                    <strong id="rf-breakdown"></strong>
                    <label class="rf-only" for="rf-only"><input id="rf-only" type="checkbox"> Outside areas only</label>
                </div>
                <div id="rf-nearby">
                    <button type="button" class="rf-alt" id="rf-shelter">Nearest shelter</button>
                    <button type="button" class="rf-alt" id="rf-hospital">Nearest hospital</button>
                </div>
                <small id="rf-source"></small>
            </div>
            <div id="rf-caution" role="status"></div>
        </div>
        <div class="rf-tools">
            <label for="rf-search">Find a resource<input id="rf-search" type="search" placeholder="Name or district" maxlength="100"></label>
            <label for="rf-district">District<select id="rf-district"></select></label>
            <label for="rf-kind">Resource type<select id="rf-kind">
                <option value="">All types</option>
                <option value="Police">Police</option>
                <option value="Fire &amp; rescue">Fire &amp; rescue</option>
                @foreach($types as $type)<option>{{ $type }}</option>@endforeach
            </select></label>
            <button id="rf-clear" class="rf-alt">Clear filters</button>
        </div>
        <details class="rf-box rf-place" id="rf-place">
            <summary id="rf-summary">Find nearest · choose a starting point</summary>
            <p>Distances are straight lines to each destination. Sorting uses this tab only. Local road previews require separate consent. No saved alert location or GPS is used.</p>
            <div class="rf-actions">
                <label for="rf-lat">Latitude<input id="rf-lat" type="number" min="-85" max="85" step="0.000001" required autocomplete="off"></label>
                <label for="rf-lng">Longitude<input id="rf-lng" type="number" min="-180" max="180" step="0.000001" required autocomplete="off"></label>
                <button id="rf-nearest">Sort by distance</button>
                @if($local)<button id="rf-demo" class="rf-alt">Use demo point</button>@endif
                <button id="rf-pick" class="rf-alt" aria-pressed="false">Pick on map</button>
                <button id="rf-remove" class="rf-alt">Clear point</button>
            </div>
            <small>Opening the map shares tile requests for the displayed area with OpenStreetMap. Leaflet loads from jsDelivr.</small>
        </details>
        <div id="rf-point" role="status"></div>
        @if($local || $roadEnabled)
        <div role="region" id="rf-planner" aria-labelledby="rf-plan-title" hidden
                 data-url="{{ route('routing.resources.suggest') }}" data-token="{{ csrf_token() }}"
                 data-revision="{{ $routeRevision }}" data-drill="{{ $local ? 'yes' : 'no' }}"
                 data-road="{{ $roadEnabled ? 'yes' : 'no' }}">
            <div class="rf-row">
                <h3 id="rf-plan-title"><svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="#16589a" stroke-width="2" aria-hidden="true"><circle cx="5" cy="18" r="3"/><circle cx="19" cy="6" r="3"/><path d="M8 18h9a3 3 0 0 0 0-6H7a3 3 0 0 1 0-6h9"/></svg>Route preview</h3>
                <span class="rf-exercise">No live road data</span>
            </div>
            <p id="rf-plan-copy"></p>
            <div class="rf-plan-form">
                <label for="rf-mode" id="rf-mode-wrap">Network
                    <select id="rf-mode" autocomplete="off"></select>
                </label>
                <label for="rf-gate" id="rf-gate-wrap">Start
                    <select id="rf-gate" autocomplete="off">
                        <option value="north">North gate</option>
                        <option value="east">East gate</option>
                        <option value="town">Town gate</option>
                    </select>
                </label>
                <div id="rf-from" hidden></div>
                <button id="rf-run" type="button">Calculate preview</button>
            </div>
            <label class="rf-tick" id="rf-consent-wrap" hidden>
                <input type="checkbox" id="rf-consent" autocomplete="off">
                <span>Send my chosen point once to DMEAS and its local road service. The service may log coordinates.</span>
            </label>
            <div id="rf-plan-state" role="status"></div>
            <div id="rf-result" hidden>
                <div class="rf-row">
                    <div>
                        <strong id="rf-length"></strong>
                        <small id="rf-endpoints"></small>
                    </div>
                    <div class="rf-plan-ops">
                        <button type="button" id="rf-view">Show on map</button>
                        <button type="button" id="rf-dismiss" class="rf-alt">Clear preview</button>
                    </div>
                </div>
                <small id="rf-gaps"></small>
            </div>
            <small id="rf-plan-limit">Road closures and access are unknown. This preview is not an approved evacuation route.</small>
        </div>
        @endif
        <div class="rf-grid">
            <div class="rf-box">
                <div class="rf-row rf-pad"><h2>Resources <span id="rf-count"></span></h2><small id="rf-sort"></small></div>
                <div id="rf-list" role="group" aria-label="Active resources"></div>
            </div>
            <div class="rf-box" id="rf-stage">
                <div class="rf-row rf-pad">
                    <h2>Resource map</h2>
                    <button class="rf-alt" id="rf-fit" hidden>Fit results</button>
                </div>
                <div id="rf-intro">
                    <svg width="108" height="79" viewBox="0 0 108 79" aria-hidden="true">
                        <path d="M5 24L34 15L71 24L103 15V63L72 73L34 63L5 73Z" fill="#fff" stroke="#83acbd" stroke-width="2"/>
                        <path d="M34 16V63M71 24V73M6 53L35 36L72 54L101 41" fill="none" stroke="#b0d5cd" stroke-width="3"/>
                        <path d="M54 57S34 35 34 23A20 20 0 1 1 74 23C74 35 54 57 54 57" fill="#145674"/>
                        <path d="M43 23L54 13L65 23V33H43Z" fill="#fff"/><path d="M51 33V24H57V33" fill="#edbc58"/>
                    </svg>
                    <button id="rf-open">Show map</button>
                    <p>Uses Leaflet from jsDelivr and OpenStreetMap tiles. The directory also works without the map.</p>
                </div>
                <div id="rf-map" role="region" aria-label="Map of resources, confirmed areas and routes" hidden></div>
                <div class="rf-warn" id="rf-tiles" hidden>Some tiles failed. Use the directory. <button class="rf-alt" id="rf-retry">Retry tiles</button></div>
                <div class="rf-legend" id="rf-legend" hidden>Numbers match the list · Gold dot = chosen point · Dashed line = saved route</div>
                <div id="rf-zone-key" class="rf-legend" hidden></div>
                <div id="rf-detail" class="rf-pad" aria-live="polite"></div>
            </div>
        </div>
    </div>
</div>
<script src="{{ asset('dmeas-finder.js').'?v=directory1' }}" defer></script>
@endsection
