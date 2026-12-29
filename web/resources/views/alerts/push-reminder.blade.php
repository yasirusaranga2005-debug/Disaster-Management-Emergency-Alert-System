{{-- Render only on the first signed-in document and on Local alerts for the #bp deep link. --}}
@php
    $dmPushFirst = request()->isMethod('GET') && !request()->expectsJson()
        && !request()->hasHeader('X-DMEAS-Panel') && config('browser_push.enabled')
        && \App\Services\BrowserPush::eligible($dmUser)
        && session()->pull('dmeas_push_signin') === (string) $dmUser->getKey();
@endphp
@if($dmPushFirst || request()->routeIs('alerts.index'))
    <link rel="stylesheet" href="{{ asset('dmeas-push-reminder.css') }}">
    @if($dmPushFirst)
        <template id="dpr-template">
            <dialog id="dpr" role="alertdialog" aria-labelledby="dpr-title" aria-describedby="dpr-info"
                    data-state="{{ route('alerts.push.state') }}" data-viewer="{{ $dmUser->getKey() }}">
                <button id="dpr-close" type="button" aria-label="Close reminder">
                    <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M5 5l14 14M19 5 5 19"/></svg>
                </button>
                <div class="dpr-symbol" aria-hidden="true">
                    <svg width="42" height="42" viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M17 8V6a3 3 0 0 1 6 0v2m-7 24a4.5 4.5 0 0 0 8 0M10 19v-2a10 10 0 0 1 20 0v2c0 5 4 6 4 8 0 1-1 2-2 2H8c-1 0-2-1-2-2 0-2 4-3 4-8Z"/>
                        <path d="M4 16a15 15 0 0 1 4-9m24 0a15 15 0 0 1 4 9"/>
                    </svg>
                    <b>!</b>
                </div>
                <div class="dpr-label">Action needed</div>
                <h2 id="dpr-title">Device notifications are off</h2>
                <p id="dpr-info">Turn on notifications to get local alert reminders when this tab is closed. You can still read your alerts in DMEAS.</p>
                <a id="dpr-go" href="{{ route('alerts.index') }}#bp" autofocus>
                    <span>Set up notifications</span>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-7-7 7 7-7 7"/></svg>
                </a>
                <button id="dpr-later" type="button">Remind me next sign-in</button>
            </dialog>
        </template>
    @endif
    <script defer src="{{ asset('dmeas-push-reminder.js') }}"></script>
@endif
