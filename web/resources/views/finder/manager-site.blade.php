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
            <a href="{{ route('routing.resources.manage', ['edit'=>$p['entry']->resource_key]) }}">{{ $p['entry']->name }}</a>
        </small>
    @elseif(!$p['district_id'])
        <small>District unavailable</small>
    @endif
</div>
