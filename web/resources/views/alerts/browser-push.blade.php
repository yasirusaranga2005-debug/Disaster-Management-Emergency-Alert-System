<link rel="stylesheet" href="{{ asset('dmeas-push.css') }}">
<section id="bp" hidden aria-labelledby="bp-title" data-feed="{{ route('alerts.push.state') }}"
    data-worker="{{ asset('dmeas-push-sw.js') }}" data-viewer="{{ request()->user()->getKey() }}"
    data-token="{{ csrf_token() }}">
    <div class="la-row">
        <h2 id="bp-title"><svg width="19" height="22" viewBox="0 0 20 24" stroke="currentColor" stroke-width="1.7" fill="none" aria-hidden="true"><rect x="3" y="2" width="14" height="20" rx="3"/><path d="M7 5h6M8 19h4"/></svg> Device notifications</h2>
        <b class="la-pill" id="bp-badge">Checking</b>
    </div>
    <p id="bp-status" role="status" aria-live="polite"></p>
    <p id="bp-test-status" role="status" hidden></p>
    <p id="bp-error" role="alert" hidden></p>
    <div id="bp-actions">
        <button type="button" id="bp-enable" hidden>Enable on this browser</button>
        <button type="button" id="bp-test" hidden>Send a test in 15 seconds</button>
        <button type="button" class="la-light" id="bp-stop" hidden>Turn off on this browser</button>
        <button type="button" class="la-light" id="bp-retry" hidden>Check again</button>
    </div>
    <details>
        <summary>How this works</summary>
        <p>Opt in on a personal device for 24 hours or until sign-out. A browser push service receives an encrypted, generic reminder. DMEAS stores the encrypted subscription and removes it when you turn it off.</p>
        <p>New incident matches still require an active alert location. Updates to earlier alerts can continue. Open Local alerts to see details. Delivery can be delayed or missed.</p>
    </details>
</section>
<script src="{{ asset('dmeas-push.js') }}" defer></script>
