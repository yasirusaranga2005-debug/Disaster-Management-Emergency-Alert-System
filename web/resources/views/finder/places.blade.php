@php
    $places = \App\Services\DirectoryPlaces::candidates($rows, $districts);
    $ready = count(array_filter($places, fn ($p) => !$p['entry'] && $p['district_id']));
@endphp
<details class="rf-box fp-review" @if($errors->has('places') || $errors->has('places.*') || $errors->has('reviewed')) open @endif>
    <summary>Review public facilities <span>Matara &amp; Galle · {{ $ready }} available to add</span></summary>
    <form method="post" action="{{ route('routing.resources.places') }}" class="rf-pad">
        @csrf
        <p>Check each pin and name against the linked sources. These are approximate sites. Confirm the correct entrance separately. Publishing adds a directory listing only. It does not contact the service or approve a route.</p>
        <div class="fp-items">
        @foreach($places as $id => $p)
            <div class="fp-site">
                <small>{{ $p['district'] }} · {{ $p['service'] }}</small>
                @if($p['entry'] || !$p['district_id'])
                    <strong>{{ $p['name'] }}</strong>
                @else
                    <label><input type="checkbox" name="places[]" value="{{ $id }}"> {{ $p['name'] }}</label>
                @endif
                <p>{{ $p['address'] }}</p>
                <small>{{ $p['lat'] }}, {{ $p['lng'] }} · Approximate</small>
                <div class="fp-sources">
                    <a href="{{ $p['source'] }}" target="_blank" rel="noopener noreferrer">{{ $p['label'] }}<svg aria-hidden="true" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 11L14 2M6 2h8v8"/></svg></a>
                    <a href="{{ $p['pin'] }}" target="_blank" rel="noopener noreferrer">Location source<svg aria-hidden="true" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7"><path d="M5 11L14 2M6 2h8v8"/></svg></a>
                </div>
                @if($p['entry'])
                    <small>{{ $p['entry']->resource_key === $id ? 'Already added' : 'Possible match' }} ·
                        <a href="{{ route('routing.resources.manage', ['edit'=>$p['entry']->resource_key]) }}#rf-edit">{{ $p['entry']->name }}</a>
                    </small>
                @elseif(!$p['district_id'])
                    <small>District unavailable</small>
                @endif
            </div>
        @endforeach
        </div>
        <small>Sources checked 29 December 2026 · Selected map data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a>, ODbL. Opening a source visits another site.</small>
        @if($ready)
            <label class="fp-confirm"><input type="checkbox" name="reviewed" value="1" required> I checked the selected names and locations for publication.</label>
            <button type="submit">Publish selected</button>
        @endif
    </form>
</details>
