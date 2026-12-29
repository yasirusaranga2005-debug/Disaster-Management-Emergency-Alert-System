@extends('auth.layout')
@section('title', 'My reports')

@section('content')
<style>
    main > section { width: min(1000px, 92%); padding: 0; border: 0; background: transparent; margin: 28px auto 50px; }
    .reports { color: #22272c; overflow-wrap: anywhere; }
    .reports a, .reports button { font-size: 15px; }
    .reports h1 { margin-top: 12px; }
    .reports p { margin: 5px 0 0; }
    .reports a:hover { text-decoration-thickness: 2px; }
    .reports .back { display: inline-flex; gap: 6px; align-items: center; }
    .heading, .tools, .report-line, .paging, .viewer-top { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
    .reports .primary { background: #214d76; color: #fff; padding: 11px 18px; border-radius: 4px; text-decoration: none; font-weight: 600; }
    .reports .primary:hover { background: #173957; }
    .tools { margin: 24px 0 10px; font-size: 14px; color: #465564; flex-wrap: wrap; gap: 4px 12px; }
    .tools strong { font-size: 16px; color: #273443; }
    #sync-text[data-error] { color: #882525; }
    .report, .empty { background: white; border-radius: 6px; border: 1px solid #d3dae0; margin-bottom: 12px; }
    .report summary { cursor: pointer; display: block; padding: 19px 24px; list-style: none; }
    .report summary::-webkit-details-marker { display: none; }
    .report summary:hover { background: #f8fafc; border-radius: 6px; }
    .report[open] summary { border-bottom: 1px solid #dce1e5; }
    .summary-details { display: flex; gap: 5px 16px; flex-wrap: wrap; color: #50606e; font-size: 14px; }
    .report-title { display: block; color: #202d38; font-size: 19px; margin: 4px 0; line-height: 1.35; }
    .ref { font: 14px/1.5 Consolas, monospace; color: #43505d; user-select: all; }
    .summary-main { min-width: 0; flex: 1; }
    .status { font-size: 14px; font-weight: 600; border-radius: 4px; color: #224c71; background: #e9f1fa; padding: 4px 10px; max-width: 32%; }
    .status[data-state="Reported"] { color: #744c0f; background: #fff2d7; }
    .status[data-state="Closed"], .status[data-state="Situation Under Control"], .status[data-state="Verified"] { color: #225a3f; background: #e6f3eb; }
    .status[data-state="Rejected"] { color: #812b20; background: #fcecea; }
    .chevron { color: #365875; flex-shrink: 0; }
    .report[open] .chevron { transform: rotate(180deg); }
    .report-body { display: grid; grid-template-columns: minmax(0, 1.55fr) minmax(220px, 1fr); gap: 24px; padding: 22px 24px 25px; }
    .report-body h2, .empty h2, .viewer-top h2 { font-size: 17px; margin: 0; }
    .report-body .description { color: #35434f; font-size: 15px; white-space: pre-wrap; max-height: 220px; overflow: auto; }
    .report-body dl { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); gap: 14px 20px; margin: 19px 0; }
    .report-body dt, .timeline time { font-size: 14px; color: #54616d; }
    .report-body dd { margin: 2px 0 0; font-size: 15px; }
    .attachments { border-top: 1px solid #dce1e5; padding-top: 16px; }
    .attachments ul { list-style: none; display: flex; padding: 0; flex-wrap: wrap; gap: 9px; margin: 10px 0 0; }
    .attachments a { display: inline-flex; gap: 7px; align-items: center; padding: 9px 10px; color: #214d76; border: 1px solid #bdcad5; border-radius: 4px; text-decoration: none; font-weight: 600; font-size: 14px; }
    .attachments a:hover { background: #f1f6fa; }
    .attachments small { font-weight: 400; font-size: 12px; color: #526270; }
    .history { border-left: 1px solid #dce1e5; padding-left: 24px; }
    .timeline { list-style: none; padding: 0; margin: 16px 0 0; }
    .timeline li { padding: 0 0 18px 22px; position: relative; font-size: 15px; color: #465564; }
    .timeline li:not(:last-child)::after { content: ''; position: absolute; top: 14px; left: 5px; bottom: -5px; width: 2px; background: #cdd7e0; }
    .timeline li::before { content: ''; border: 2px solid #8699a8; height: 8px; width: 8px; background: white; position: absolute; left: 0; top: 5px; border-radius: 50%; }
    .timeline li:last-child { color: #203952; padding-bottom: 0; font-weight: 600; }
    .timeline li:last-child::before { border-color: #214d76; background: #214d76; }
    .timeline time { display: block; margin-top: 2px; font-weight: 400; }
    .reports .pending { margin-top: 14px; font-size: 14px; }
    .empty { margin-top: 20px; padding: 24px; }
    .paging { margin: 24px 0; font-size: 14px; }
    .viewer { border: 0; width: min(890px, 94%); padding: 16px; border-radius: 6px; color: #22272c; }
    .viewer::backdrop { background: rgba(16,28,40,.72); }
    .viewer-top { margin-bottom: 12px; }
    .viewer img, .viewer video { display: block; object-fit: contain; width: 100%; max-height: 72vh; max-height: 72dvh; background: #14212b; }
    .viewer button { width: auto; padding: 8px 15px; margin: 0; font-size: 15px; }
    .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    @media (max-width: 720px) {
        body { background: #f4f5f6; }
        main > section { width: 92%; margin-top: 18px; }
        .heading { flex-wrap: wrap; gap: 14px; }
        .reports .primary { text-align: center; }
        .tools { margin-top: 18px; }
        .report summary, .report-body { padding: 16px; }
        .report-line { display: grid; grid-template-columns: minmax(0,1fr) auto; gap: 10px; }
        .summary-main { grid-column: 1/-1; }
        .ref { font-size: 12px; }
        .status { max-width: 100%; justify-self: start; }
        .report-body { grid-template-columns: minmax(0,1fr); gap: 20px; }
        .history { border-top: 1px solid #dce1e5; border-left: 0; padding: 16px 0 0; }
        .report-body dl { gap: 12px; }
    }
    @media (max-width: 450px) {
        .reports .primary { width: 100%; }
        .report-body dl { grid-template-columns: 1fr; }
        .report-body dd { margin-top: 0; }
    }
</style>
<div class="reports" id="reports">
    <a class="back" href="{{ route('dashboard') }}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 12H4m7-7-7 7 7 7"/></svg>
        Back to dashboard
    </a>
    <div class="heading">
        <div>
            <h1>My reports</h1>
            <p>Open a report to see its history and evidence. Times are local to Sri Lanka.</p>
        </div>
        <a class="primary" href="{{ route('reports.create') }}">Report a disaster</a>
    </div>
    @if ($reports->isEmpty())
        <div class="empty">
            <h2>No reports yet</h2>
            <p>When you submit a report, you can check its progress here.</p>
        </div>
    @else
        <div class="tools">
            <strong>{{ $page->total() }} {{ $page->total() === 1 ? 'report' : 'reports' }}</strong>
            <span id="sync-text"></span>
        </div>
        <noscript><p>Reload this page to see new statuses. Automatic updates need JavaScript.</p></noscript>
        <div id="updates" class="sr-only" role="status"></div>
        @foreach ($reports as $r)
            @php($latest = $r['history'][array_key_last($r['history'])]['status'] ?? 'No status yet')
            <details class="report" data-reference="{{ $r['reference'] }}" @if ($loop->first) open @endif>
                <summary>
                    <span class="report-line">
                        <span class="summary-main">
                            <span class="summary-details">
                                <span>{{ $r['category'] }} &middot; {{ $r['district'] }}</span>
                                <span>Reported {{ $r['reported'] }}</span>
                            </span>
                            <strong class="report-title">{{ $r['title'] }}</strong>
                            <span class="ref">{{ $r['reference'] }}</span>
                        </span>
                        <span class="status" data-state="{{ $latest }}">{{ $latest }}</span>
                        <svg class="chevron" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="21" height="21"><path d="m6 9 6 6 6-6"/></svg>
                    </span>
                </summary>
                <div class="report-body">
                    <div>
                        <h2>What happened</h2>
                        <p class="description">{{ $r['description'] }}</p>
                        <dl>
                            <div><dt>Estimated severity</dt><dd>{{ $r['severity'] }}</dd></div>
                            <div><dt>Time of incident</dt><dd>{{ $r['occurred'] ?? 'Not provided' }}</dd></div>
                            <div><dt>Nearby landmark</dt><dd>{{ $r['landmark'] ?? 'Not provided' }}</dd></div>
                            <div><dt>Latitude, longitude</dt><dd>{{ $r['latitude'] }}, {{ $r['longitude'] }}</dd></div>
                        </dl>
                        <div class="attachments">
                            <h2>Evidence ({{ count($r['media']) }})</h2>
                            @if ($r['media']->isEmpty())
                                <p>No files attached.</p>
                            @else
                                <ul>
                                @foreach ($r['media'] as $file)
                                    <li>
                                        <a href="{{ $file['url'] }}" data-type="{{ $file['video'] ? 'video' : 'image' }}">
                                            <svg width="17" height="17" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" fill="none" aria-hidden="true">
                                                @if ($file['video'])
                                                    <rect x="2" y="5" width="13" height="14" rx="2"/><path d="M15 10l7-4v12l-7-4"/>
                                                @else
                                                    <rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="1.8"/><path d="m3 18 5-5 4 4 4-5 5 6"/>
                                                @endif
                                            </svg>
                                            {{ $file['video'] ? 'Video' : 'Photo' }} {{ $loop->iteration }}
                                            <small>{{ $file['format'] }}</small>
                                        </a>
                                    </li>
                                @endforeach
                                </ul>
                            @endif
                        </div>
                    </div>
                    <div class="history">
                        <h2>Status history</h2>
                        <ol class="timeline">
                            @foreach ($r['history'] as $event)
                                <li>{{ $event['status'] }}<time>{{ $event['at'] }}</time></li>
                            @endforeach
                        </ol>
                        <p class="pending" @if ($latest !== 'Reported') hidden @endif>Awaiting officer verification.</p>
                    </div>
                </div>
            </details>
        @endforeach
        @if ($page->hasPages())
            <nav class="paging" aria-label="Report pages">
                @if ($page->previousPageUrl()) <a href="{{ $page->previousPageUrl() }}">Newer reports</a> @else <span></span> @endif
                <span>Page {{ $page->currentPage() }} of {{ $page->lastPage() }}</span>
                @if ($page->nextPageUrl()) <a href="{{ $page->nextPageUrl() }}">Older reports</a> @else <span></span> @endif
            </nav>
        @endif
        <dialog id="viewer" class="viewer" aria-labelledby="file-heading">
            <div class="viewer-top">
                <h2 id="file-heading">Evidence</h2>
                <button type="button" id="close-file">Close</button>
            </div>
            <div id="file-content"></div>
        </dialog>
    @endif
</div>

@if ($reports->isNotEmpty())
<script>
(() => {
    const byId = id => document.getElementById(id);
    const viewer = byId('viewer');
    const content = byId('file-content');
    const reports = [...document.querySelectorAll('.report')];
    const sync = byId('sync-text');
    const url = new URL({{ \Illuminate\Support\Js::from(route('my-reports.status')) }});
    reports.forEach(row => url.searchParams.append('refs[]', row.dataset.reference));

    function clearFile() {
        const player = content.querySelector('video');
        if (player) {
            player.pause();
            player.removeAttribute('src');
            player.load();
        }
        content.replaceChildren();
    }
    byId('close-file').addEventListener('click', () => viewer.close());
    viewer.addEventListener('close', clearFile);

    for (const link of document.querySelectorAll('.attachments a')) {
        link.addEventListener('click', event => {
            if (!viewer.showModal || event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            clearFile();
            const label = link.textContent.trim().replace(/\s+/g, ' ');
            byId('file-heading').textContent = label;
            const video = link.dataset.type === 'video';
            const media = document.createElement(video ? 'video' : 'img');
            if (video) {
                media.controls = true;
                media.playsInline = true;
                media.preload = 'metadata';
                media.setAttribute('aria-label', label);
            } else {
                media.alt = label;
            }
            media.addEventListener('error', () => {
                if (content.firstChild !== media) return;
                const error = document.createElement('p');
                error.setAttribute('role', 'alert');
                error.textContent = 'This file could not be displayed. Check your connection and sign-in, or contact the administrator.';
                content.replaceChildren(error);
            });
            content.replaceChildren(media);
            viewer.showModal();
            media.src = link.href;
        });
    }

    const clock = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Colombo', hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
    const pollSeconds = 5;
    const cadence = 'Updates every ' + pollSeconds + ' seconds';
    sync.textContent = cadence;
    let timer, active = null, stopped = false;

    function update(row, events) {
        const list = row.querySelector('.timeline');
        const badge = row.querySelector('.status');
        const latest = events.at(-1)?.status ?? 'No status yet';
        if (events.length === list.children.length && latest === badge.textContent) return;

        const items = events.map(entry => {
            const li = document.createElement('li');
            const time = document.createElement('time');
            time.textContent = entry.at;
            li.append(document.createTextNode(entry.status), time);
            return li;
        });
        list.replaceChildren(...items);
        badge.textContent = latest;
        badge.dataset.state = latest;
        row.querySelector('.pending').hidden = latest !== 'Reported';
        byId('updates').textContent = row.querySelector('.report-title').textContent + ' — ' + latest;
    }

    function lock() {
        stopped = true;
        clearInterval(timer);
        if (viewer.open) viewer.close();
        clearFile();
        const link = document.createElement('a');
        link.href = {{ \Illuminate\Support\Js::from(route('dashboard')) }};
        link.textContent = 'Return to dashboard';
        byId('reports').replaceChildren('This report list is no longer available. ', link);
    }

    async function refresh() {
        if (stopped || document.hidden || active) return;
        const controller = new AbortController();
        active = controller;
        const timeout = setTimeout(() => controller.abort(), 9000);
        try {
            const response = await fetch(url, {
                headers: {Accept: 'application/json'}, credentials: 'same-origin',
                cache: 'no-store', signal: controller.signal
            });
            if (response.redirected || [401,403,404,419].includes(response.status)) {
                lock();
                return;
            }
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (!reports.every(row => Array.isArray(data.reports?.[row.dataset.reference]))) throw new Error();
            for (const row of reports) update(row, data.reports[row.dataset.reference]);
            sync.removeAttribute('data-error');
            sync.textContent = 'Checked ' + clock.format(new Date()) + ' · ' + cadence;
        } catch {
            if (!document.hidden) {
                sync.dataset.error = 'true';
                sync.textContent = 'Showing the last known status. Retrying automatically.';
            }
        } finally {
            clearTimeout(timeout);
            active = null;
        }
    }

    // Avoid overlapping requests on slow connections. Only poll visible reports.
    function schedule() {
        clearInterval(timer);
        if (!stopped && !document.hidden) {
            timer = setInterval(refresh, pollSeconds * 1000);
        }
    }

    function resume() {
        schedule();
        refresh();
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clearInterval(timer);
            active?.abort();
        } else {
            resume();
        }
    });
    window.addEventListener('dmeas:reports', () => refresh());
    window.addEventListener('online', resume);
    window.addEventListener('pageshow', e => { if (e.persisted) resume(); });
    schedule();
})();
</script>
@endif
@endsection
