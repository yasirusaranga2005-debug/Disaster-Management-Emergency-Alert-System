@extends('auth.layout')
@section('title', $role==='civilian' ? 'Announcements' : 'Messages')
@section('content')
<div class="cm" id="cm" data-feed="{{ route('routing.messages.updates') }}"
     data-send="{{ route('routing.messages.send') }}" data-read="{{ route('routing.messages.read') }}">
    <div class="cm-row">
        <h1>{{ $role==='civilian' ? 'Announcements' : 'Messages' }}</h1>
        <small id="cm-live">Connecting…</small>
    </div>
    <p>{{ $role==='civilian' ? 'Officer updates for incidents you received as local alerts.' : 'Coordinate active assignments and follow officer announcements.' }} Times are local to Sri Lanka.</p>
    <noscript>Enable JavaScript to load messages.</noscript>
    <div id="cm-alert" role="alert" hidden></div>
    <div id="cm-body" hidden>
        @if($role!=='civilian')
        <div class="cm-tabs">
            <button id="cm-chat">Assignment chat</button>
            <button id="cm-news">Announcements</button>
        </div>
        @endif
        <div class="cm-grid">
            <aside class="cm-box" id="cm-rooms" hidden>
                <h2>Active assignments</h2>
                <div id="cm-list"></div>
            </aside>
            <div class="cm-box cm-thread">
                <div class="cm-row cm-pad">
                    <div><h2 id="cm-title"></h2><small id="cm-context"></small></div>
                    <button class="cm-alt" id="cm-mark" hidden>Mark shown as read</button>
                </div>
                <div class="cm-row cm-pager">
                    <button class="cm-alt" id="cm-older" hidden>← Older</button>
                    <button class="cm-alt" id="cm-latest" hidden>Latest →</button>
                </div>
                <div id="cm-stream" aria-label="Messages" tabindex="0"></div>
                <div class="cm-pad" id="cm-compose" hidden>
                    <form id="cm-form" method="post" action="{{ route('routing.messages.send') }}">
                        @csrf
                        @if($role==='officer')
                            <div id="cm-to" hidden>
                                <label for="cm-target">Announcement audience</label>
                                <select id="cm-target"></select>
                                <small>Choose one audience. Civilian announcements reach the original alert recipients. Do not share internal or personal information.</small>
                            </div>
                        @endif
                        <label for="cm-text" id="cm-label">Message</label>
                        <textarea id="cm-text" rows="3" maxlength="1000" required autocomplete="off" placeholder="Write a short update…"></textarea>
                        <div class="cm-row"><small id="cm-limit">0 / 1,000</small><button id="cm-send" type="submit">Send message</button></div>
                    </form>
                </div>
                <div id="cm-info" role="status"></div>
            </div>
        </div>
    </div>
</div>
@endsection
