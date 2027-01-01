<div class="rf-box rf-pad rm-editor" id="rf-edit">
    @php
        $value = static function ($name, $fallback = '') use ($record) {
            $value = old($name, $record?->{$name} ?? $fallback);
            return is_scalar($value) ? (string)$value : '';
        };
    @endphp
    <h2>Resource details</h2>
    @if($record && \App\Services\DirectoryPlaces::sample($record))
        <p class="rf-warn">This entry is excluded from the main directory.</p>
    @endif
    <form method="post" action="{{ route('routing.resources.save') }}">
        @csrf
        <input type="hidden" name="resource_key" value="{{ $value('resource_key',$key) }}">
        <input type="hidden" name="revision" value="{{ $value('revision',0) }}">
        <label for="rf-name">Resource name</label>
        <input id="rf-name" name="name" value="{{ $value('name') }}" maxlength="120" required>
        <div class="rf-pair">
            <div>
                <label for="rf-kind">Type</label>
                <select name="kind" id="rf-kind" required>
                    @foreach($types as $type)<option @selected($value('kind') === $type)>{{ $type }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="rf-district">District</label>
                <select id="rf-district" name="district_id" required>
                    <option value="">Select district</option>
                    @foreach($districts as $d)
                        <option value="{{ $d->id }}" @selected($value('district_id') === (string)$d->id)>{{ $d->name }}{{ $d->active ? '' : ' (inactive)' }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <label for="rf-desc">Public description</label>
        <textarea name="description" id="rf-desc" rows="2" maxlength="280" required>{{ $value('description') }}</textarea>
        <div class="rf-pair">
            <div><label for="rf-lat">Destination latitude</label>
                <input id="rf-lat" name="latitude" type="number" min="-85" max="85" step="0.000001" value="{{ $value('latitude') }}" required></div>
            <div><label for="rf-lng">Destination longitude</label>
                <input id="rf-lng" name="longitude" type="number" min="-180" max="180" step="0.000001" value="{{ $value('longitude') }}" required></div>
        </div>
        <label for="rf-state">Directory status</label>
        <select id="rf-state" name="active" required>
            <option value="0" @selected($value('active',0)==='0')>Inactive · hidden</option>
            <option value="1" @selected($value('active',0)==='1')>Active · visible</option>
        </select>
        <div class="rf-route">
            <div class="rf-row"><h3>Evacuation route · optional</h3>
                @if($record?->route_name)<span class="rf-type">{{ $record->approved ? 'Approved route' : 'Draft route' }}</span>@endif
            </div>
            <p>Enter 2–60 points in order, one latitude, longitude pair per line. The final point must equal the destination above.</p>
            <label for="rf-title">Route name</label>
            <input id="rf-title" name="route_name" maxlength="120" value="{{ $value('route_name') }}">
            <label for="rf-points">Route points</label>
            <textarea rows="4" id="rf-points" name="route_points" maxlength="2400" placeholder="Latitude, longitude">{{ $value('route_points') }}</textarea>
            <label class="rf-tick" for="rf-approve"><input type="checkbox" id="rf-approve" name="approve" value="1">
                I checked this route and approve it for display.</label>
            <small>Saving without approval hides the route immediately on the server. Reapprove it after every edit. Leave both route fields blank to remove it from this version.</small>
        </div>
        <div class="rm-actions">
            <button type="submit">Save version</button>
            <a class="rf-link rf-alt" href="{{ $manageUrl }}">Cancel</a>
        </div>
    </form>
    @if($record)
        <details><summary>Version history ({{ count($history) }})</summary>
            @foreach($history as $row)
                <p>v{{ $row->revision }} · {{ $row->name }} · {{ $row->active ? 'Active' : 'Inactive' }} · {{ $row->approved ? 'Approved' : ($row->route_name ? 'Draft' : 'No route') }}
                <small>{{ \App\Services\ResourceDirectory::localTime($row->reviewed_at) }} (Sri Lanka)</small></p>
            @endforeach
        </details>
    @endif
</div>
