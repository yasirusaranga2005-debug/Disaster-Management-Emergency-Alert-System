@extends('auth.layout')
@section('title','Reporting lists')
@section('content')
@php
    $district = $kind === 'district';
    $single = $district ? 'district' : 'disaster type';
    $title = $district ? 'Districts' : 'Disaster types';
@endphp
<link rel="stylesheet" href="{{ asset('dmeas-catalogue.css') }}">
<div id="cl" data-kind="{{ $kind }}" data-viewer="{{ $viewer }}" data-label="{{ $single }}"
     data-home="{{ route('routing.catalogue.index',['kind'=>$kind]) }}"
     data-url="{{ route('routing.catalogue.save',$kind) }}" data-records="{{ json_encode($rows,JSON_THROW_ON_ERROR) }}">
    <div class="cl-line">
        <h1>Reporting lists</h1>
        <span id="cl-live" hidden></span>
    </div>
    <p>Manage the choices people see when they report a disaster. Existing reports keep their original names.</p>
    <nav class="cl-tabs" aria-label="Reporting lists">
        <a href="{{ route('routing.catalogue.index') }}" @if($district) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="2.8"/></svg>Districts
        </a>
        <a href="{{ route('routing.catalogue.index',['kind'=>'category']) }}" @if(!$district) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3h8l10 10-8 8L3 11Z"/><circle cx="7.5" cy="7.5" r="1.2"/></svg>Disaster types
        </a>
    </nav>
    <div id="cl-warn" class="cl-notice" role="alert" hidden></div>
    <div id="cl-done" class="cl-ok" role="status" hidden></div>
    <div class="cl-box">
        <div class="cl-line cl-head">
            <div><h2>{{ $title }} <span id="cl-count">{{ count($rows) }}</span></h2><p id="cl-totals"></p></div>
            <button id="cl-add" type="button" hidden><span aria-hidden="true">＋</span> Add {{ $single }}</button>
        </div>
        <div class="cl-tools" id="cl-tools" hidden>
            <label>Find a {{ $single }}
                <span class="cl-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
                    <input type="search" maxlength="100" id="cl-q" placeholder="Search by name" autocomplete="off">
                </span>
            </label>
            <label>Status
                <select id="cl-filter"><option value="">All statuses</option><option value="1" selected>Active</option><option value="0">Inactive</option></select>
            </label>
            <button class="plain" id="cl-clear" type="button">Clear filters</button>
        </div>
        <div class="cl-row cl-label" aria-hidden="true"><span>{{ ucfirst($single) }}</span><span>Status</span><span>Reports</span><span>Changes</span><span></span></div>
        <div id="cl-list"></div>
        <noscript>
            <p>Enable JavaScript to manage these entries or receive updates.</p>
            @foreach($rows as $row)
                <div class="cl-line cl-head">{{ $row['name'] }} <b>{{ $row['active']?'Active':'Inactive' }}</b></div>
            @endforeach
        </noscript>
        <div class="cl-line cl-foot" hidden id="cl-foot">
            <span id="cl-page" role="status"></span>
            <div><button type="button" id="cl-prev" class="plain">Previous</button>
                <button type="button" id="cl-next" class="plain">Next</button></div>
        </div>
    </div>
    <div class="cl-tip">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-9v.25"/></svg>
        <div>@if($district) Adding a district does not create an authority or a response team.
             @else New types have no automatic radius. An officer must confirm the affected area.
             @endif
             <a href="{{ route('routing.authorities') }}">Manage authority links →</a></div>
    </div>
    <dialog id="cl-dialog" aria-labelledby="cl-title">
        <div class="cl-line">
            <h2 id="cl-title">Manage {{ $single }}</h2>
            <button type="button" class="plain" id="cl-close" aria-label="Close">×</button>
        </div>
        <div id="cl-error" class="cl-notice" role="alert" hidden></div>
        <p id="cl-loading" role="status">Loading entry…</p>
        <form id="cl-form" hidden>
            @csrf
            <div id="cl-edit">
                <div id="cl-summary"></div>
                <label id="cl-actions">Action<select id="cl-action"></select></label>
                <label id="cl-names">{{ ucfirst($single) }} name
                    <input type="text" id="cl-name" maxlength="{{ $district?100:80 }}" autocomplete="off">
                </label>
                <label id="cl-reasons">Reason for change
                    <input type="text" id="cl-reason" maxlength="500" placeholder="Briefly explain this change" autocomplete="off">
                </label>
                <p id="cl-hint"></p>
                <div class="cl-buttons"><button class="plain" type="button" id="cl-cancel">Cancel</button>
                    <button type="submit" id="cl-review">Review change</button></div>
            </div>
            <div id="cl-confirm" hidden>
                <div id="cl-preview"></div>
                <div class="cl-buttons">
                    <button class="plain" type="button" id="cl-back">Back</button>
                    <button type="button" id="cl-save">Confirm change</button>
                </div>
            </div>
        </form>
        <div id="cl-history" hidden>
            <h3>Change history</h3>
            <small>Newest first · Sri Lanka time</small>
            <div id="cl-events"></div>
            <div class="cl-buttons"><button class="plain" id="cl-newer" type="button">Newer</button>
                <button class="plain" id="cl-older" type="button">Older</button></div>
        </div>
    </dialog>
</div>
<script src="{{ asset('dmeas-catalogue.js') }}" defer></script>
@endsection
