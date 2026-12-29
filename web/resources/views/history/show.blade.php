@extends('auth.layout')
@section('title','Incident record')
@section('content')
<link rel="stylesheet" href="{{ asset('dmeas-history.css') }}">
<div id="ih" data-viewer="{{ $actor }}" data-url="{{ route('routing.history.show',['reference'=>$report->reference,'part'=>$page]+$filters) }}"
     data-reference="{{ $report->reference }}" data-stamp="{{ $stamp }}">
    <div class="ih-row ih-back"><a href="{{ route('routing.history.index',$filters) }}">← Incident history</a>
        <span id="ih-live" hidden></span>
    </div>
    <div id="ih-warning" role="alert" hidden></div>
    <div id="ih-saved" role="status" hidden></div>
    <div class="ih-layout">
        <div id="ih-record">@include('history.record')</div>
        <div class="ih-box ih-compose">
            <h2>Add a correction</h2>
            <p>Internal history only. This keeps the original, status, alert area and team assignments unchanged.</p>
            <p><a href="#ih-ledger">View correction history</a></p>
            <noscript>Enable JavaScript to review and submit corrections.</noscript>
            <form id="ih-form" hidden method="post" action="{{ route('routing.history.store',$report->reference) }}"
                  data-key="{{ $key }}" data-revision="{{ $report->revision }}" data-version="{{ $version }}"
                  data-values="{{ json_encode($current,JSON_THROW_ON_ERROR) }}">
                @csrf
                <label for="ih-field">Field</label>
                <select id="ih-field" required>
                    @foreach(\App\Services\IncidentHistory::FIELDS as $field=>$label)
                        <option value="{{ $field }}" data-max="{{ \App\Services\IncidentHistory::LIMITS[$field] }}">{{ $label }}</option>
                    @endforeach
                </select>
                <div class="ih-current"><small>Current wording</small><div class="ih-text" id="ih-before"></div></div>
                <label for="ih-value">Corrected wording</label>
                <textarea id="ih-value" rows="3" required aria-describedby="ih-limit"></textarea>
                <small id="ih-limit"></small>
                <label for="ih-reason">Reason for correction</label>
                <textarea id="ih-reason" rows="3" maxlength="1000" required placeholder="Explain what you checked and why the wording needs to change."></textarea>
                <p>Leave out private contact details. Saved entries cannot be edited or deleted.</p>
                <div id="ih-message" role="alert" hidden></div>
                <button type="submit" id="ih-review">Review correction</button>
                <button type="button" id="ih-rebase" hidden>Use latest version and review again</button>
                <a id="ih-reload" href="{{ route('routing.history.show',['reference'=>$report->reference]+$filters) }}" hidden>Reload record</a>
            </form>
        </div>
    </div>
    <dialog id="ih-dialog" aria-labelledby="ih-confirm-title">
        <h2 id="ih-confirm-title">Confirm correction</h2>
        <span class="ih-ref">{{ $report->reference }}</span>
        <p id="ih-preview-field"></p>
        <dl>
            <div><dt>Before</dt><dd class="ih-text" id="ih-preview-before"></dd></div>
            <div class="ih-after"><dt>After</dt><dd class="ih-text" id="ih-preview-after"></dd></div>
            <div><dt>Reason</dt><dd class="ih-text" id="ih-preview-reason"></dd></div>
        </dl>
        <p>This adds a permanent entry. It will not reopen the incident or send an alert.</p>
        <div class="ih-confirm"><button type="button" id="ih-cancel" autofocus>Cancel</button>
            <button type="button" id="ih-save">Save correction</button></div>
    </dialog>
</div>
<script src="{{ asset('dmeas-history.js') }}" defer></script>
@endsection
