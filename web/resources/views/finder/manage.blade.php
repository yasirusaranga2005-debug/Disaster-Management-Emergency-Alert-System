@extends('auth.layout')
@section('title', 'Manage resources')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-finder.css') }}">
<div class="rf">
    <div class="rf-head">
        <div><h1>Manage resources</h1><p>Review each destination and its evacuation route before publishing.</p></div>
        <a class="rf-link" href="{{ route('routing.resources') }}">View resource finder →</a>
    </div>
    <link rel="stylesheet" href="{{ asset('dmeas-directory.css') }}">
    <p class="fp-note">Check the destination and its public details before publishing. Sample entries stay hidden from the public directory when sample resources are off.</p>
    @if(session('notice'))<p class="rf-success" role="status">{{ session('notice') }}</p>@endif
    @if($errors->any())
        <div role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif
    @include('finder.places')
    <div class="rf-grid">
        <div class="rf-box">
            <div class="rf-row rf-pad">
                <h2>Directory ({{ $rows->count() }})</h2>
                <a href="{{ route('routing.resources.manage') }}#rf-edit">+ Add new</a>
            </div>
            @if($local)
                <form class="rf-demo" method="post" action="{{ route('routing.resources.demo') }}">
                    @csrf
                    <button class="rf-alt">Load Matara demo</button>
                    <small>Add missing examples only. The sample route starts as a draft.</small>
                </form>
            @endif
            @forelse($rows as $item)
                <a class="rf-entry" @if($key === $item->resource_key) aria-current="true" @endif
                   href="{{ route('routing.resources.manage',['edit'=>$item->resource_key]) }}#rf-edit">
                    <b>{{ $item->name }}</b>
                    <small>{{ $item->kind }} · {{ $item->district }} · v{{ $item->revision }}</small>
                    <small>{{ !$local && \App\Services\DirectoryPlaces::sample($item) ? 'Hidden sample' : (!$item->active || !$item->enabled ? 'Hidden' : 'Active') }} · {{ $item->approved ? 'Approved route' : ($item->route_points ? 'Draft route' : 'No route') }}</small>
                </a>
            @empty
                <p class="rf-pad">No resources yet. Add a destination to begin.</p>
            @endforelse
        </div>
        <div class="rf-box rf-pad" id="rf-edit">
            @php
                $value = static function ($name, $fallback = '') use ($record) {
                    $value = old($name, $record?->{$name} ?? $fallback);
                    return is_scalar($value) ? (string)$value : '';
                };
            @endphp
            <h2>{{ $record ? 'Edit resource · v'.$record->revision : 'Add resource' }}</h2>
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
                    <h3>Evacuation route · optional</h3>
                    <p>Enter 2–60 points in order, one latitude, longitude pair per line. The final point must equal the destination above.</p>
                    <label for="rf-title">Route name</label>
                    <input id="rf-title" name="route_name" maxlength="120" value="{{ $value('route_name') }}">
                    <label for="rf-points">Route points</label>
                    <textarea rows="4" id="rf-points" name="route_points" maxlength="2400" placeholder="Latitude, longitude">{{ $value('route_points') }}</textarea>
                    <label class="rf-tick" for="rf-approve"><input type="checkbox" id="rf-approve" name="approve" value="1">
                        I checked this route and approve it for display.</label>
                    <small>Saving without approval hides the route immediately on the server. Reapprove it after every edit. Leave both route fields blank to remove it from this version.</small>
                </div>
                <button type="submit">Save version</button>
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
    </div>
</div>
@endsection
