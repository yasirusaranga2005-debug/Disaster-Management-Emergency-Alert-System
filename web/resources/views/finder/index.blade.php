@extends('auth.layout')
@section('title', 'Emergency resources')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-finder.css').'?v=48' }}">
<link rel="stylesheet" href="{{ asset('dmeas-leaflet-1.9.4.css') }}">
<link rel="stylesheet" href="{{ asset('dmeas-nearby.css').'?v=1' }}">
<link rel="stylesheet" href="{{ asset('dmeas-alertmap.css').'?v=1' }}">
<div class="rf" id="rf" data-snapshot="{{ $routeRevision }}" data-feed="{{ route('routing.resources.updates', ['areas' => 1]) }}" data-admin="{{ $admin ? 'yes' : 'no' }}"
     data-map-url="{{ route('routing.map') }}" data-zones="{{ json_encode($zones, JSON_THROW_ON_ERROR) }}"
     data-exact="{{ $exact ? 'yes' : 'no' }}" data-items="{{ json_encode($items,JSON_THROW_ON_ERROR) }}">
    <div class="rf-head">
        <div>
            <h1>Emergency resources</h1>
            <p>Choose a starting point and a service, then select a place on the map or list.</p>
        </div>
        @if($admin)<a class="rf-link" href="{{ route('routing.resources.manage') }}">Manage resources →</a>@endif
        <small id="rf-sync" hidden></small>
    </div>
    <link rel="stylesheet" href="{{ asset('dmeas-directory.css') }}">
    <div id="rf-warning" role="alert" hidden></div>
    <noscript id="rf-basic" class="rf-box rf-pad">
        <p>Enable JavaScript for filters and maps. Reload to check for changes.</p>
        @forelse(array_filter($items,static fn($row)=>!isset($row['source'])) as $item)
            <h2>{{ $item['name'] }}</h2>
            <p>{{ $item['district'] }} · {{ $item['service'] ?? $item['kind'] }} · {{ $item['info'] }}</p>
            @if($item['affected'])<p class="rf-risk">Inside a mapped area · {{ implode(' · ', $item['affected']) }}</p>@endif
            @if($item['held'])<p>Route withheld for area review.</p>@endif
            <small>@unless($item['held']){{ $item['route']['name'] ?? 'No approved evacuation route' }} · @endunless Reviewed {{ $item['reviewed'] }} (Sri Lanka)</small>
        @empty
            <p>No active resources.</p>
        @endforelse
    </noscript>
    <div id="rf-body" hidden>
        <div id="rf-area" class="rf-box" hidden>
            <label for="rf-zone">Incident</label>
            <select id="rf-zone"></select>
            <div id="rf-area-info"></div>
            <span id="rf-zone-count"></span>
        </div>
        <div class="rf-box nf-steps">
            <div class="nf-start">
                <h2><span class="nf-number">1</span> Where are you starting?</h2>
                <div class="nf-controls">
                    <button id="rf-locate" type="button" aria-describedby="rf-gps-hint">
                        <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" stroke="currentColor" stroke-width="2" fill="none"><circle cx="12" cy="12" r="8"/><circle cx="12" cy="12" r="3" fill="currentColor"/><path d="M12 0v4m0 16v4M0 12h4m16 0h4"/></svg>
                        <span id="rf-locate-label">Use my location</span>
                    </button>
                    <button id="rf-pick" type="button" class="rf-alt" aria-pressed="false">Pick on map</button>
                    <button id="rf-remove" type="button" class="nf-text" hidden>Clear</button>
                </div>
                <small id="rf-gps-hint">One check, with permission. Map tiles share the visible area with OpenStreetMap.</small>
                <div id="rf-geo" role="status" hidden></div>
                <details id="rf-place">
                    <summary id="rf-summary">Enter coordinates</summary>
                    <div class="rf-actions">
                        <label for="rf-lat">Latitude<input id="rf-lat" type="number" min="-85" max="85" step="0.000001" required autocomplete="off"></label>
                        <label for="rf-lng">Longitude<input id="rf-lng" type="number" min="-180" max="180" step="0.000001" required autocomplete="off"></label>
                        <button id="rf-nearest" type="button">Use point</button>
                        @if($local)<button id="rf-demo" type="button" class="rf-alt">Use demo point</button>@endif
                    </div>
                </details>
            </div>
            <div class="nf-service">
                <h2><span class="nf-number">2</span> What do you need?</h2>
                <div id="rf-nearby" class="nf-controls" role="group" aria-label="Choose a service">
                    <button type="button" class="rf-alt" id="rf-hospital" aria-pressed="false">Nearest hospital</button>
                    <button type="button" class="rf-alt" id="rf-shelter" aria-pressed="false">Nearest shelter</button>
                    <button type="button" class="rf-alt" id="rf-all" aria-pressed="true">All types</button>
                </div>
                <div class="am-range">
                    <label for="rf-radius">Search radius</label>
                    <select id="rf-radius" autocomplete="off">
                        <option value="2">2 km</option><option value="5">5 km</option>
                        <option value="10" selected>10 km</option><option value="20">20 km</option><option value="50">50 km</option>
                    </select>
                    <small id="rf-basis"></small>
                </div>
                <div class="nf-checks">
                    <label class="rf-only" for="rf-only"><input id="rf-only" type="checkbox" autocomplete="off"> Outside areas only</label>
                    <span id="rf-breakdown"></span>
                </div>
                <label class="am-reference" hidden><input id="rf-references" type="checkbox" autocomplete="off"> Include unconfirmed NSDI shelter sites</label>
                <small id="rf-caution"></small>
            </div>
            <details id="rf-filters">
                <summary>More filters <span id="rf-applied"></span></summary>
                <div class="rf-tools">
                    <label for="rf-search">Search by name<input id="rf-search" type="search" placeholder="Name, district or service" maxlength="100" autocomplete="off"></label>
                    <label for="rf-district">District<select id="rf-district" autocomplete="off"></select></label>
                    <label for="rf-kind">Resource type<select id="rf-kind" autocomplete="off">
                        <option value="">All types</option>
                        <option value="Medical centre">Medical centre</option>
                        <option value="Specialist care">Specialist care</option>
                        <option value="Ambulance station">Ambulance station</option>
                        <option value="Police">Police</option>
                        <option value="Fire &amp; rescue">Fire &amp; rescue</option>
                        @foreach($types as $type)<option>{{ $type }}</option>@endforeach
                    </select></label>
                    <button type="button" id="rf-clear" class="rf-alt">Clear filters</button>
                </div>
            </details>
        </div>
        <div id="rf-point" role="status"></div>
        <div class="nf-result" id="rf-result-bar">
            <h2><span class="nf-number">3</span> Choose a destination</h2>
            <div class="nf-basis"><strong id="rf-source"></strong><span id="rf-best" aria-live="polite"></span></div>
            <button type="button" id="rf-jump" class="rf-alt" hidden>View details ↓</button>
        </div>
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
                        <button type="button" id="rf-view">Fit preview</button>
                        <button type="button" id="rf-dismiss" class="rf-alt">Clear preview</button>
                    </div>
                </div>
                <small id="rf-gaps"></small>
            </div>
            <small id="rf-plan-limit">Road closures and access are unknown. This preview is not an approved evacuation route.</small>
        </div>
        @endif
        <div class="rf-grid">
            <div class="rf-box" id="rf-options">
                <div class="rf-row rf-pad"><h2>Resources <span id="rf-count"></span></h2><small id="rf-sort"></small></div>
                <div id="rf-list" role="group" aria-label="Active resources"></div>
                <div id="rf-pages" hidden>
                    <button type="button" class="rf-alt" id="rf-back">Previous</button>
                    <small id="rf-showing"></small>
                    <button type="button" class="rf-alt" id="rf-next">Next</button>
                </div>
            </div>
            <div class="rf-box" id="rf-stage">
                <div class="rf-row rf-pad">
                    <h2>Resource map</h2>
                    <div class="nf-maptools">
                        <button type="button" id="rf-to-list" class="rf-alt">List ↓</button>
                        <button type="button" class="rf-alt" id="rf-fit" hidden>Fit results</button>
                    </div>
                </div>
                <div id="rf-intro" role="status"><span id="rf-map-state">Loading map…</span>
                    <button id="rf-open" type="button" hidden>Retry map</button>
                </div>
                <div id="rf-picking" hidden>Tap a starting point on the map. <button id="rf-cancel-pick" type="button" class="rf-alt">Cancel</button></div>
                <div id="rf-map" role="region" aria-label="Map of resources, confirmed areas and routes" hidden></div>
                <div class="rf-warn" id="rf-tiles" hidden>Some tiles failed. Use the directory. <button class="rf-alt" id="rf-retry">Retry tiles</button></div>
                <div class="rf-legend" id="rf-legend" hidden>Gold outline = selected · Number = grouped sites · Purple dashes = approved route</div>
                <div id="rf-symbols" hidden></div>
                <div id="rf-zone-key" class="rf-legend" hidden></div>
            </div>
            <div id="rf-detail" class="rf-box rf-pad" aria-live="polite" tabindex="-1"></div>
        </div>
        <div class="fp-note">Pins are approximate. Confirm availability and access with the facility. This directory does not dispatch a team.
            @if($local)<strong>Sample resources enabled.</strong>@endif
            <small>Map tiles and selected location data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a> · ODbL. Tile requests disclose the displayed area. Route previews need separate permission.</small>
        </div>
    </div>
</div>
<script src="{{ asset('dmeas-leaflet-1.9.4.js') }}" defer></script>
<script src="{{ asset('dmeas-finder.js').'?v=alertmap1' }}" defer></script>
@endsection
