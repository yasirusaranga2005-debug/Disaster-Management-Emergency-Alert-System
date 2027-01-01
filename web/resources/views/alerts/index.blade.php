@extends('auth.layout')
@section('title', 'Local alerts')
@section('content')
<div class="la" id="la-page">
    <div class="la-head">
        <div>
            <h1>Local alerts</h1>
            <p>Follow verified incidents near your selected location. Times are shown in Sri Lanka time.</p>
        </div>
        <div class="la-live" role="status" id="la-live">Checking for updates…</div>
    </div>
    <noscript><p role="alert">Enable JavaScript for live updates, GPS and the map. Reload to check manually.</p></noscript>
    @if(session('notice'))
        <p class="la-info" role="status">{{ session('notice') }}</p>
    @endif
    <div class="la-grid">
        <aside class="la-settings">
            <div class="la-art" aria-hidden="true">
                <svg viewBox="0 0 350 98" width="100%" height="98" preserveAspectRatio="xMidYMid slice" fill="none">
                    <path fill="#dcecef" d="M0 0h350v98H0z"/>
                    <path fill="#b1d8e2" d="M0 60Q80 26 150 81T350 35V98H0Z"/>
                    <path fill="#c5e2d1" d="M-10 42 66 58 153-8H0ZM228 98l45-53 92 33v26z"/>
                    <path stroke="#fff" stroke-width="5" d="M-5 20 117 52 202-5M50-9l12 46 67 64M221-10l68 121M262 40l100-25M216 83l160-28"/>
                    <path stroke="#fff" stroke-width="2" d="M88 38 145-5m-40 68 91-56m121-16 14 75m-38 43-36-86"/>
                    <g stroke="#267391"><circle cx="175" cy="57" r="66" opacity=".25"/><circle cx="175" cy="57" r="47" opacity=".45"/>
                        <circle cx="175" cy="57" r="29" fill="#85c5d4" fill-opacity=".6"/></g>
                    <ellipse cx="175" cy="62" rx="10" ry="3" fill="#145572" opacity=".24"/>
                    <path d="M175 62s-18-17-18-29a18 18 0 1 1 36 0c0 12-18 29-18 29Z" fill="#194d71" stroke="#fff" stroke-width="2"/>
                    <circle cx="175" cy="33" r="6.5" fill="#ffcf74"/>
                </svg>
            </div>
            <div class="la-pad">
                <div class="la-row">
                    <h2>Alert location</h2>
                    <b id="la-mode" class="la-pill {{ $until ? 'is-on' : '' }}">{{ $until ? 'On' : 'Off' }}</b>
                </div>
                <p id="la-expiry">{{ $until ? 'Matching until '.$until.'.' : 'Choose a point to receive new alerts here.' }}</p>
                <details id="la-editor" @if($errors->any()) open @endif>
                    <summary id="la-change">{{ $until ? 'Change location' : 'Set location' }}</summary>
                    <p>Choose a point or request a one-time GPS reading.</p>
                    <div class="la-row la-actions">
                        <button type="button" class="la-light" id="la-gps">Use GPS</button>
                        <button type="button" class="la-light" id="la-open">Pick on map</button>
                    </div>
                    <p class="la-small">Opening the map loads Leaflet from jsDelivr and area tiles from OpenStreetMap.</p>
                    <div id="la-map" hidden aria-label="Pick a point or type the coordinates below"></div>
                    <p id="la-result" role="status">You can also enter coordinates below.</p>
                    @if($errors->any())
                        <div role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
                    @endif
                    <form action="{{ route('alerts.save') }}" method="post" autocomplete="off">
                        @csrf
                        <div class="la-fields">
                            <div>
                                <label for="la-lat">Latitude</label>
                                <input type="number" id="la-lat" name="latitude" min="-90" max="90" step="0.000001" required>
                            </div>
                            <div>
                                <label for="la-lng">Longitude</label>
                                <input type="number" id="la-lng" name="longitude" min="-180" max="180" step="0.000001" required>
                            </div>
                        </div>
                        <label class="la-consent"><input type="checkbox" name="consent" value="1" required>
                            <span>I agree to store this point in DMEAS to match new alerts for one hour. @if(\App\Jobs\DisasterEmail::enabled()) Matching alerts may be emailed to my verified address. @endif</span>
                        </label>
                        <button type="submit">Save for 1 hour</button>
                    </form>
                </details>
                <form action="{{ route('alerts.stop') }}" method="post" id="la-stop" @if(!$until) hidden @endif>
                    @csrf
                    <button type="submit" class="la-light">Remove location</button>
                </form>
                <p class="la-small la-note">No continuous tracking. Removing the point stops new matches. Earlier alerts and their updates remain in your inbox.</p>
            </div>
            @include('alerts.browser-push')
        </aside>
        <div class="la-feed">
            <div id="la-announce" role="status" class="la-sr"></div>
            <div id="la-list" tabindex="-1">@include('alerts.list')</div>
            <p class="la-small">Device notifications are optional. Check this inbox for details. @if(\App\Jobs\DisasterEmail::enabled()) New matching alerts can also reach your verified email. @endif No SMS is sent.</p>
        </div>
    </div>
</div>
@endsection
