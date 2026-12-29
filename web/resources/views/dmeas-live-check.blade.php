<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Private channel test | DMEAS</title>
    <link rel="stylesheet" href="/dmeas-live-check.css">
    <script src="/dmeas-live-check.js" defer></script>
</head>
<body>
<header><div>
    <strong><svg width="31" height="32" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="1.8" aria-hidden="true"><path d="M6 4a14 14 0 0 0 0 19M26 4a14 14 0 0 1 0 19M10 7a9 9 0 0 0 0 12M22 7a9 9 0 0 1 0 12M10 30l6-17 6 17M12 25h8"/><circle cx="16" cy="12" r="3.2" stroke="#f5bd54" fill="#f5bd54"/></svg>DMEAS</strong>
    <a href="{{ route('dashboard') }}">Back to dashboard <span aria-hidden="true">→</span></a>
</div></header>
<main id="live" data-channel="{{ $channel }}" data-key="{{ $publicKey }}" data-port="{{ $port }}">
    <p class="eyebrow">Local diagnostics</p>
    <h1>Private channel test</h1>
    <p>Check that this browser can receive a private update for your signed-in account.</p>
    <section aria-label="Connection test">
        <div class="summary">
            <div class="role"><svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg>{{ $role }}</div>
            <span id="state">Ready</span>
        </div>
        <ol>
            @foreach (['Connect to Reverb', 'Authorize this account', 'Join the private channel', 'Queue the test message', 'Match the receipt'] as $label)
                <li><span class="dot" aria-hidden="true">{{ $loop->iteration }}</span><span>{{ $label }}</span><b>Waiting</b></li>
            @endforeach
        </ol>
        <footer>
            <p id="note" role="status" aria-live="polite">Only a random test code will be sent. No emergency alert will be issued.</p>
            <button id="run" type="button" disabled>Run test</button>
        </footer>
        <noscript>Enable JavaScript to run this test.</noscript>
    </section>
    <p class="hint">This check closes its connection when it finishes. Existing live updates continue as usual.</p>
</main>
</body>
</html>
