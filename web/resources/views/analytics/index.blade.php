@extends('auth.layout')
@section('title', 'Incident analytics')
@section('content')
<div id="an" data-source="{{ route('routing.analytics.updates',$filters) }}" data-viewer="{{ $viewer }}" data-role="{{ $role }}">
    <div class="an-row an-top">
        <div>
            <h1>Incident analytics</h1>
            <p>Reports across Sri Lanka · Latest outcomes for the selected reporting dates</p>
        </div>
        <div class="an-tools">
            <a id="an-csv" href="{{ route('routing.analytics.csv',$filters) }}">
                <svg width="18" height="18" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 15v6h16v-6"/></svg>
                Export CSV
            </a>
            <button type="button" hidden id="an-print">Print / PDF</button>
        </div>
    </div>
    <form class="an-box" action="{{ route('routing.analytics') }}" method="get" id="an-filters">
        @foreach(['from'=>'Reported from','to'=>'Through'] as $name=>$label)
            <div><label for="an-{{ $name }}">{{ $label }}</label>
            <input type="date" name="{{ $name }}" id="an-{{ $name }}" value="{{ $filters[$name] }}" min="2000-01-01" max="2100-12-31" required></div>
        @endforeach
        @foreach(['district'=>'District','category'=>'Disaster type','severity'=>'Severity'] as $name=>$label)
            <div><label for="an-{{ $name }}">{{ $label }}</label>
            <select id="an-{{ $name }}" name="{{ $name }}">
                <option value="">All</option>
                @foreach($options[$name] as $key=>$item)
                <option value="{{ $key }}" @selected((string)($filters[$name]??'')===(string)$key)>{{ $item }}</option>
                @endforeach
            </select></div>
        @endforeach
        <div class="an-actions"><button type="submit">Apply</button><a href="{{ route('routing.analytics') }}">Reset</a></div>
    </form>
    <div id="an-error" role="alert" hidden></div>
    <div id="an-printable">
        <div class="an-row an-scope">
            <span>{{ $filters['from'] }} – {{ $filters['to'] }} · {{ implode(' · ',$scope) }}</span>
            <span id="an-live">As of {{ $stamp }} · Sri Lanka</span>
        </div>
        <div id="an-results">@include('analytics.summary')</div>
    </div>
    <noscript>Reload for the latest figures. Use your browser’s Print command to save a PDF.</noscript>
</div>
<script defer src="{{ asset('dmeas-analytics.js') }}"></script>
@endsection
