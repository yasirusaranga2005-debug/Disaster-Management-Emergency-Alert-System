@extends('auth.layout')
@section('title', 'Manage resources')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-finder.css') }}">
<link rel="stylesheet" href="{{ asset('dmeas-directory.css') }}">
<link rel="stylesheet" href="{{ asset('dmeas-manager.css') }}">
@php
    $manageUrl = route('routing.resources.manage');
    $heading = match ($panel) {
        'new' => 'Add resource', 'edit' => 'Edit resource', 'import' => 'Import Resources',
        'deactivate' => 'Deactivate resource', default => 'Manage resources',
    };
@endphp
<div class="rf rm">
    @if($panel !== 'directory')
        <a class="rm-back" href="{{ $manageUrl }}">← Back to directory</a>
    @endif
    <div class="rf-head rm-head">
        <div>
            <h1>{{ $heading }}</h1>
            @if($panel === 'directory')
                <p>Manage the locations and routes shown in the resource finder.</p>
            @elseif($panel === 'edit')
                <p>{{ $record->name }} · Version {{ $record->revision }}</p>
            @elseif($panel === 'new')
                <p>Check the public details and destination before activating this resource.</p>
            @elseif($panel === 'import')
                <p>Select facilities from the Matara and Galle directory.</p>
            @endif
        </div>
        @if($panel === 'directory')
            <div class="rm-actions">
                <a class="rf-link rf-alt" href="{{ route('routing.resources.manage',['panel'=>'import']) }}">
                    @include('finder.manager-icon',['icon'=>'import']) Import Resources
                </a>
                <a class="rf-link" href="{{ route('routing.resources.manage',['panel'=>'new']) }}">
                    @include('finder.manager-icon',['icon'=>'plus']) Add new
                </a>
            </div>
        @endif
    </div>
    @if(session('notice'))<p class="rf-success" role="status">{{ session('notice') }}</p>@endif
    @if($errors->any())
        <div role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif
    @if($panel === 'directory')
        @include('finder.manager-directory')
    @elseif($panel === 'import')
        @include('finder.manager-import')
    @elseif($panel === 'deactivate')
        <div class="rf-box rf-pad rm-confirm">
            <h2>{{ $record->name }}</h2>
            <small>{{ $record->kind }} · Version {{ $record->revision }}</small>
            <p>Deactivating this resource removes it from the public finder. Its version history stays available.</p>
            @if($record->route_name)
                <p>The saved route will be kept as a draft. Check and approve it again before publishing it.</p>
            @endif
            <form method="post" action="{{ route('routing.resources.deactivate') }}">
                @csrf
                <input type="hidden" name="resource_key" value="{{ $record->resource_key }}">
                <input type="hidden" name="revision" value="{{ $record->revision }}">
                <div class="rm-actions">
                    <button type="submit" name="confirmed" value="1" class="rm-danger">Confirm deactivation</button>
                    <a class="rf-link rf-alt" href="{{ $manageUrl }}">Cancel</a>
                </div>
            </form>
        </div>
    @else
        @include('finder.manager-editor')
    @endif
</div>
@endsection
