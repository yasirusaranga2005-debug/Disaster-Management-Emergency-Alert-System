@extends('auth.layout')
@section('title','Incident history')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-history.css') }}">
<div id="ih" data-viewer="{{ $actor }}" data-url="{{ route('routing.history.index',$filters) }}">
    <div class="ih-row">
        <div>
            <h1>Incident history</h1>
            <p>Reports you last reviewed, including closed incidents. Times are local to Sri Lanka.</p>
        </div>
        <span id="ih-live" hidden></span>
    </div>
    <form class="ih-search" method="get" action="{{ route('routing.history.index') }}">
        <input type="hidden" name="box" value="{{ $filters['box'] }}">
        <label for="ih-q">Find a reviewed report</label>
        <div>
            <input id="ih-q" type="search" name="q" maxlength="150" value="{{ $filters['q'] }}" placeholder="Title, reference, district or disaster type">
            <button type="submit">Search</button>
            @if($filters['q']!=='')<a href="{{ route('routing.history.index',['box'=>$filters['box']]) }}">Clear</a>@endif
        </div>
    </form>
    <div id="ih-warning" role="alert" hidden></div>
    <div id="ih-list">@include('history.list')</div>
    <noscript>Reload to see changes. Enable JavaScript to review and submit a correction.</noscript>
</div>
<script src="{{ asset('dmeas-history.js') }}" defer></script>
@endsection
