@extends('auth.layout')
@section('title','System monitoring')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-monitoring.css') }}">
<div id="mon" data-viewer="{{ $viewer }}" data-source="{{ route('routing.monitor.updates',$f) }}">
    <div class="mo-top">
        <div>
            <h1>System monitoring</h1>
            <p>Service checks and account activity · Sri Lanka time</p>
        </div>
        <div class="mo-tools">
            <span id="mo-live">Loaded {{ $health['clock'] }}</span>
            <button type="button" id="mo-refresh" hidden aria-label="Refresh monitoring" title="Refresh">
                <svg aria-hidden="true" viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M20 11a8 8 0 1 0-2 7M20 4v7h-7"/>
                </svg>
            </button>
        </div>
    </div>
    <div id="mo-warning" role="alert" hidden></div>
    <noscript>Reload this page to check for changes.</noscript>
    <div id="mo-health">@include('monitoring.health')</div>
    <div class="mo-box mo-log">
        <nav aria-label="Monitoring history" class="mo-tabs">
            @foreach(['activity'=>'Audit log','errors'=>'Error log'] as $key=>$label)
                <a href="{{ route('routing.monitor',['tab'=>$key,'from'=>$f['from'],'to'=>$f['to']]) }}"
                   @if($key===$f['tab']) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <span><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>Read only</span>
        </nav>
        <form id="mo-filter" action="{{ route('routing.monitor') }}" method="get">
            <input type="hidden" name="tab" value="{{ $f['tab'] }}">
            @if($f['tab']==='activity')
                <div class="mo-query"><label for="mo-q">User or incident</label>
                    <input type="search" id="mo-q" name="q" maxlength="100" value="{{ $f['q'] }}" placeholder="Name, #ID or reference"></div>
            @endif
            <div class="mo-kind"><label for="mo-action">{{ $f['tab']==='activity' ? 'Action' : 'Category' }}</label>
                <select id="mo-action" name="action">
                    <option value="">{{ $f['tab']==='activity' ? 'All actions' : 'All categories' }}</option>
                    @foreach($labels as $key=>$label)
                        <option value="{{ $key }}" @selected($key===$f['action'])>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @foreach(['from'=>'From','to'=>'Through'] as $key=>$label)
                <div><label for="mo-{{ $key }}">{{ $label }}</label>
                    <input type="date" id="mo-{{ $key }}" name="{{ $key }}" value="{{ $f[$key] }}" required min="2000-01-01" max="2100-12-31"></div>
            @endforeach
            <div class="mo-actions">
                <button type="submit">Apply</button>
                <a href="{{ route('routing.monitor',['tab'=>$f['tab']]) }}">Reset</a>
            </div>
        </form>
        <p id="mo-dates">Choose up to 31 days. Filters apply to the log below.</p>
        <div id="mo-results">@include('monitoring.results')</div>
    </div>
    <p class="mo-foot">Account names reflect current profiles. A failed attempt does not identify who entered the password.</p>
</div>
<script src="{{ asset('dmeas-monitoring.js') }}" defer></script>
@endsection
