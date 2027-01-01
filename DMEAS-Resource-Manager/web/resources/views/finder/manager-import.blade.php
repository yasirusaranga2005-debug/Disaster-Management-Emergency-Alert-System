@php
    $places = \App\Services\DirectoryPlaces::candidates($rows, $districts);
    $ready = count(array_filter($places, fn ($p) => !$p['entry'] && $p['district_id']));
    $available = array_filter($places, fn ($p) => !$p['entry'] && $p['district_id']);
    $others = array_diff_key($places, $available);
@endphp
<div class="rf-box fp-review">
    <form method="post" action="{{ route('routing.resources.places') }}" class="rf-pad">
        @csrf
        <div class="rf-row"><h2>Review public facilities</h2><span class="rf-type">{{ $ready }} available to add</span></div>
        @if($ready)
            <p>Check names and approximate locations using the source links. Verify the entrance separately. Publishing creates a directory listing only. Dispatch and route approval are separate.</p>
            <div class="fp-items">
                @foreach($available as $id => $p)
                    @include('finder.manager-site')
                @endforeach
            </div>
            <label class="fp-confirm"><input type="checkbox" name="reviewed" value="1" required> I checked the selected names and locations for publication.</label>
            <div class="rm-actions">
                <button type="submit">Publish selected</button>
                <a class="rf-link rf-alt" href="{{ $manageUrl }}">Cancel</a>
            </div>
        @else
            <p>All listed facilities are already matched or unavailable for import.</p>
        @endif
    </form>
    @if($others)
        <details class="rm-matches">
            <summary>Existing matches and unavailable facilities ({{ count($others) }})</summary>
            <div class="fp-items">
                @foreach($others as $id => $p)
                    @include('finder.manager-site')
                @endforeach
            </div>
        </details>
    @endif
    <div class="rm-credit"><small>Sources checked 29 December 2026 · Selected map data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a>, ODbL. Opening a source visits another site.</small></div>
</div>
@if($local)
    <form class="rf-demo" method="post" action="{{ route('routing.resources.demo') }}">
        @csrf
        <button class="rf-alt">Load Matara demo</button>
        <small>Add missing examples only. The sample route starts as a draft.</small>
    </form>
@endif
