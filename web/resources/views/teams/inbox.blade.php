<link rel="stylesheet" href="{{ asset('dmeas-response.css') }}">
<div id="team-inbox" data-url="{{ route('routing.mine') }}" data-viewer="{{ request()->user()->getKey() }}">
    <div class="rp-row">
        <h2>My assignments</h2>
        <small id="team-sync">Checking for assignments…</small>
    </div>
    <div id="rp-note" role="status"></div>
    <div id="team-results" aria-live="polite"></div>
    <noscript><a href="{{ route('routing.mine') }}">View my assignments</a> · Enable JavaScript for live updates.</noscript>
    <dialog id="rp-dialog" aria-labelledby="rp-map-title">
        <div class="rp-row"><h3 id="rp-map-title">Incident location</h3>
            <button id="rp-close" type="button" class="rp-light">Close</button>
        </div>
        <p id="rp-place"></p>
        <div id="rp-map" aria-label="Reported location and affected area"></div>
        <p id="rp-map-info" role="status"></p>
    </dialog>
</div>
<script src="{{ asset('dmeas-response.js') }}" defer></script>