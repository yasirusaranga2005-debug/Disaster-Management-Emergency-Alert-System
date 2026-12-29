@extends('auth.layout')
@section('title', 'Review reports')

@section('content')
<style>
    .rq { overflow-wrap: anywhere; }
    .rq .area-help { margin: 14px 0; background: #edf5fb; padding: 13px 15px;
        border-left: 3px solid #326c98; border-radius: 4px; color: #193955; }
    .rq .area-help.manual { background: #fff7e6; border-color: #bc821f; color: #644311; }
    .rq .area-help .small { color: inherit; margin-top: 4px; }
    .rq .area-help button { margin-top: 9px; }
    .rq [hidden] { display: none !important; }
    .rq :is(p, h2, h3, dl, dd, button, label, select) { margin: 0; }
    .rq :is(button, select) { font: inherit; min-height: 42px; width: auto; padding: 8px 14px; }
    .rq button { font-size: 15px; font-weight: 600; }
    .rq button:disabled { cursor: default; opacity: .55; }
    .rq .plain { background: white; border: 1px solid #aebfcd; color: var(--blue); }
    .rq .plain:hover { background: #eef5fb; }
    .rq .bar, .rq .filters, .rq .files, .rq .meta {
        display: flex; align-items: center; gap: 10px 16px; flex-wrap: wrap;
    }
    .rq .bar { justify-content: space-between; }
    .rq p { line-height: 1.5; }
    .rq .sub { margin-top: 5px; }
    .rq .filters { align-items: end; margin: 22px 0; }
    .rq .filters label { display: block; min-width: 0; font-size: 14px; font-weight: 600; }
    .rq select { display: block; width: 200px; max-width: 100%; margin-top: 5px; font-size: 16px;
        font-weight: 400; color: var(--ink); background: white; border: 1px solid #9cacba; border-radius: 5px; }
    .rq #rq-sync { font-size: 14px; }
    .rq #rq-sync::before { content: ""; display: inline-block; width: 8px; height: 8px; border-radius: 50%;
        background: #36705c; margin-right: 7px; }
    .rq #rq-sync[data-warn] { color: #834414; }
    .rq #rq-sync[data-warn]::before { background: #b16c26; }
    .rq .queue, .rq dialog { background: white; border-radius: 8px; border: 1px solid var(--line); }
    .rq .head, .rq .paging { padding: 16px 22px; }
    .rq .head h2 { font-size: 19px; }
    .rq .head p, .rq .paging p { font-size: 14px; }
    .rq .item, .rq .empty, .rq .paging { border-top: 1px solid var(--line); }
    .rq .empty { text-align: center; padding: 52px 16px; }
    .rq .item { display: grid; grid-template-columns: minmax(0,1fr) 92px 80px auto;
        gap: 18px; align-items: center; padding: 19px 22px; }
    .rq .item:hover { background: #fafcfd; }
    .rq h3 { font-size: 18px; line-height: 1.38; }
    .rq .meta { font-size: 14px; gap: 2px 12px; }
    .rq .item h3 { margin: 4px 0; }
    .rq .small { font-size: 14px; color: var(--sub); }
    .rq .ref { font: 13px/1.45 Consolas, monospace; letter-spacing: .15px; }
    .rq .level { padding: 5px 10px; border-radius: 4px; background: #e8f0f8; color: #244e74;
        font-size: 14px; font-weight: 600; justify-self: start; }
    .rq .level[data-level="Critical"] { background: #fce7e5; color: #88291d; }
    .rq .level[data-level="High"] { background: #ffefd8; color: #82430e; }
    .rq .level[data-level="Low"] { background: #e8f2ec; color: #286346; }
    .rq dialog { color: var(--ink); width: min(880px, 95%); max-width: none;
        max-height: 90vh; max-height: 90dvh; padding: 0; overflow: auto; overscroll-behavior: contain; }
    .rq dialog::backdrop { background: rgb(15 32 53 / .57); }
    body:has(.rq dialog[open]) { overflow: hidden; }
    .rq .dlg-top { background: white; border-bottom: 1px solid var(--line); padding: 12px 23px;
        position: sticky; top: 0; z-index: 3; flex-wrap: nowrap; }
    .rq .dlg-top h2 { font-size: 18px; }
    .rq .body { padding: 22px 24px; }
    .rq .body h3 { font-size: 22px; margin-bottom: 5px; }
    .rq .fact-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 17px; margin: 22px 0; }
    .rq dt { color: var(--sub); font-size: 14px; margin-bottom: 3px; }
    .rq .multiline { white-space: pre-wrap; color: var(--ink); }
    .rq .block { border-top: 1px solid var(--line); margin-top: 20px; padding-top: 17px; }
    .rq .block h3 { font-size: 17px; margin-bottom: 9px; }
    .rq .files { gap: 9px; }
    .rq #rq-map { height: 300px; margin-top: 12px; border: 1px solid var(--line); isolation: isolate; }
    .rq #rq-map img { max-width: none; }
    .rq #rq-map a { color: #174d73; }
    .rq #rq-player { padding: 14px; text-align: center; }
    .rq #rq-player :is(img,video) { display: block; max-height: 65vh; width: 100%; object-fit: contain; }
    .rq #rq-message:not(:empty) { overflow-wrap: anywhere; padding: 10px 14px; margin-bottom: 14px; background: #fff5e1; color: #714100; }
    @media (max-width: 1100px) {
        .rq .item { grid-template-columns: 1fr auto auto; gap: 11px 15px; }
        .rq .item > div { grid-column: 1/-1; }
        .rq .level { justify-self: start; }
    }
    @media (max-width: 590px) {
        .rq .item, .rq .head, .rq .paging, .rq .body, .rq .dlg-top { padding: 15px; }
        .rq .item { grid-template-columns: auto 1fr auto; gap: 10px; }
        .rq .item .small { font-size: 13px; }
        .rq .item button, .rq .paging button { padding-inline: 10px; font-size: 14px; }
        .rq .filters { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); gap: 10px; }
        .rq .filters select { width: 100%; padding: 7px; }
        .rq .filters button { justify-self: start; }
        .rq .fact-grid { grid-template-columns: minmax(0,1fr); gap: 11px; }
        .rq .ref { font-size: 12px; }
        .rq .level { padding: 4px 7px; }
        .rq .paging { gap: 6px; }
        .rq .paging p { font-size: 13px; }
        .rq .dlg-top h2 { font-size: 16px; }
    }
    .rq .choice { border: 0; margin: 0; padding: 0; min-width: 0; }
    .rq .choice .files { margin: 14px 0; }
    .rq #rq-reject { color: #902e27; border-color: #cf938f; }
    .rq #rq-verify[aria-pressed="true"] { background: #e4f0fa; border-color: #245781; }
    .rq #rq-reject[aria-pressed="true"] { background: #fcefed; border-color: #983830; }
    .rq .choice :is(input, textarea, select) { font: inherit; font-weight: 400; }
    .rq .choice :is(textarea, select, input[type=number]) {
        display: block; width: 100%; margin: 5px 0 0; padding: 9px 11px;
        color: var(--ink); background: white; border: 1px solid #93a6b7; border-radius: 4px;
    }
    .rq .choice textarea { resize: vertical; }
    .rq .choice .fact-grid { margin: 15px 0 10px; }
    .rq .choice label { display: block; font-size: 15px; }
    .rq .choice label.confirm { display: flex; align-items: start; gap: 9px; margin: 16px 0 0; font-weight: 400; }
    .rq .confirm input { width: 18px; height: 18px; flex-shrink: 0; margin: 2px 0 0; }
    .rq #rq-decision-status:empty { display: none; }
    .rq #rq-decision-status:not(:empty) { margin-top: 14px; color: #842a21; }
    .rq form[aria-busy="true"] #rq-decision-status { color: #264866; background: #eaf1f7; border-color: #295575; }
    .rq #rq-submit { margin-top: 15px; }
    .rq #rq-submit.reject { background: #91332b; }
    .rq #rq-message.saved:not(:empty) { background: #e8f3ec; color: #23543b; border-left: 4px solid #347151; }
    .rq .choice button { margin-top: 0; }
    .rq #rq-area { margin: 4px 0; }
    @media (max-width: 420px) {
        .rq .choice .files { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); }
        .rq .choice button { padding-inline: 6px; font-size: 14px; }
        .rq #rq-submit { width: 100%; }
    }
    .rq .views { display: flex; margin-top: 20px; gap: 16px; border-bottom: 1px solid #bfccd7; }
    .rq .views button {
        display: inline-flex; align-items: center; justify-content: center; gap: 8px;
        background: transparent; color: #465d73; border-radius: 0; padding: 11px 9px;
        border-bottom: 3px solid transparent; margin-bottom: -1px;
    }
    .rq .views button[aria-pressed="true"] { color: #153c60; border-color: #24547e; }
    .rq .views button:hover { background: #e9eef3; }
    .rq .views span { padding: 1px 8px; font-size: 13px; border-radius: 4px;
        background: #e1e8ef; min-width: 24px; color: #26486a; font-variant-numeric: tabular-nums; }
    .rq .views [data-tab=Verified] span { background: #dfefe6; color: #1c6141; }
    .rq .views [data-tab=Rejected] span { background: #f8e5e1; color: #8c3226; }
    .rq .filters { margin: 18px 0 22px; display: grid; gap: 14px;
        grid-template-columns: minmax(170px, 1.6fr) minmax(130px, 1fr) minmax(118px, 1fr) auto; }
    .rq .filters :is(input,select) { background: white; margin: 5px 0 0;
        height: 44px; font-size: 16px; width: 100%; border: 1px solid #9cacba; border-radius: 5px; }
    .rq .filters button { min-height: 44px; }
    .rq .meta .state { font-weight: 600; color: #1d6343; }
    .rq .meta .state.rejected { color: #883022; }
    .rq #rq-readback { margin: 18px 0; background: #eef7f1; border-left: 4px solid #337356; padding: 14px 17px; }
    .rq #rq-readback.rejected { background: #fff4f1; border-color: #a33c2b; }
    .rq #rq-readback h3 { font-size: 17px; margin: 0; }
    .rq #rq-readback .multiline { margin-top: 8px; }
    .rq #rq-message button { min-height: 34px; color: #123f63; text-decoration: underline;
        text-underline-offset: 3px; background: transparent; padding: 3px 6px; }
    @media (max-width: 840px) {
        .rq .filters { grid-template-columns: repeat(2,minmax(0,1fr)); gap: 10px; }
        .rq .filters label:first-child { grid-column: 1 / -1; }
        .rq .filters button { justify-self: start; }
    }
    @media (max-width: 540px) {
        .rq .views { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 3px; }
        .rq .views button { gap: 5px; font-size: 14px; padding: 9px 0; flex-wrap: wrap; }
        .rq .views span { padding: 1px 5px; min-width: 19px; }
        .rq .meta { gap: 2px 9px; }
        .rq .item button { padding-inline: 8px; }
    }
    @media (max-width: 365px) {
        .rq .views button { flex-direction: column; }
        .rq .item { gap: 8px; }
        .rq .item button { font-size: 13px; }
        .rq .head h2 { font-size: 17px; }
        .rq .head p { font-size: 13px; }
    }
</style>

<div class="rq" id="rq">
    <div class="bar">
        <h1>Review reports</h1>
        <p id="rq-sync">Loading reports…</p>
    </div>
    <p class="sub">Review pending reports or look up your past decisions. Times are local to Sri Lanka.</p>
    <div class="views" role="group" aria-label="Report lists" id="rq-views">
        <button type="button" data-tab="Pending" aria-pressed="true">Pending <span>–</span></button>
        <button type="button" data-tab="Verified" aria-pressed="false">Verified <span>–</span></button>
        <button type="button" data-tab="Rejected" aria-pressed="false">Rejected <span>–</span></button>
    </div>
    <noscript><p role="alert">Enable JavaScript to view the review queue.</p></noscript>
    <div class="filters">
        <label for="rq-search">Search
            <input id="rq-search" type="search" maxlength="150" autocomplete="off" placeholder="Title or reference">
        </label>
        <label>District
            <select id="rq-district">
                <option value="">All districts</option>
                @foreach ($districts as $district)
                    <option value="{{ $district->id }}">{{ $district->name }}</option>
                @endforeach
            </select>
        </label>
        <label><span id="rq-level-label">Severity</span>
            <select id="rq-level">
                <option value="">All levels</option>
                @foreach ($levels as $level)
                    <option>{{ $level }}</option>
                @endforeach
            </select>
        </label>
        <button type="button" id="rq-reset" class="plain">Clear filters</button>
    </div>
    <p id="rq-message" role="status"></p>
    <div class="queue">
        <div class="bar head">
            <h2 id="rq-count" aria-live="polite">Pending reports</h2>
            <p id="rq-sort">Newest first</p>
        </div>
        <div id="rq-rows"></div>
        <div class="bar paging" id="rq-paging" hidden>
            <button type="button" class="plain" id="rq-prev">Previous</button>
            <p id="rq-page"></p>
            <button type="button" class="plain" id="rq-next">Next</button>
        </div>
    </div>

    <dialog id="rq-detail" aria-labelledby="rq-heading">
        <div class="bar dlg-top">
            <h2 id="rq-heading">Report details</h2>
            <button type="button" class="plain" id="rq-close" autofocus>Close</button>
        </div>
        <div class="body">
            <h3 id="rq-title"></h3>
            <p id="rq-ref" class="ref"></p>
            <div id="rq-readback" hidden></div>
            <dl class="fact-grid" id="rq-facts"></dl>
            <div class="block">
                <h3>What happened</h3>
                <p id="rq-description" class="multiline"></p>
            </div>
            <div class="block">
                <div class="bar">
                    <div><h3>Incident location</h3><p id="rq-point"></p></div>
                    <button type="button" class="plain" id="rq-load-map">Show map</button>
                </div>
                <p class="small sub" id="rq-map-status" role="status"></p>
                <div id="rq-map" aria-label="Incident location map" hidden></div>
            </div>
            <div class="block">
                <h3 id="rq-evidence"></h3>
                <div class="files" id="rq-files"></div>
            </div>
            <form class="block" id="rq-decision" method="post" autocomplete="off">
                @csrf
                <fieldset class="choice" id="rq-controls">
                    <h3>Officer decision</h3>
                    <p class="small">Verification creates in-app alerts for matching civilian locations. Rejection updates the reporter only.</p>
                    <div class="files">
                        <button type="button" class="plain" id="rq-verify" aria-pressed="false"
                                aria-controls="rq-zone">Verify report</button>
                        <button type="button" class="plain" id="rq-reject" aria-pressed="false"
                                aria-controls="rq-rejection">Reject report</button>
                    </div>
                    <div id="rq-zone" hidden>
                        <p id="rq-location-summary" class="small"></p>
                        <div class="fact-grid">
                            <div>
                                <label for="rq-severity">Confirmed severity</label>
                                <select id="rq-severity" required disabled>
                                    <option value="">Select severity</option>
                                    @foreach ($levels as $level)
                                        <option>{{ $level }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="rq-radius">Affected radius (metres)</label>
                                <input type="number" id="rq-radius" disabled required aria-describedby="rq-proposal"
                                       min="1" max="100000" step="1" inputmode="numeric"
                                       placeholder="1 to 100,000">
                            </div>
                        </div>
                        <div class="area-help" id="rq-assist">
                            <strong id="rq-proposal" role="status">Choose a confirmed severity to see a suggestion.</strong>
                            <p class="small">Suggested radius only. Check the reported pin and adjust the radius if needed.</p>
                            <button class="plain" type="button" id="rq-use" hidden>Use suggested radius</button>
                        </div>
                        <button class="plain" type="button" id="rq-area">Preview area on map</button>
                        <p class="small sub">The circle uses the reported pin. If the district and pin disagree, check the location before verifying.</p>
                        <p class="small">Verification records internal referrals for all your active matches. Team assignment is separate.</p>
                        <label class="confirm" for="rq-checked">
                            <input type="checkbox" required disabled id="rq-checked">
                            <span>I checked the district, pin and affected area.</span>
                        </label>
                    </div>
                    <div id="rq-rejection" hidden>
                        <label for="rq-reason">Rejection reason</label>
                        <textarea id="rq-reason" rows="3" maxlength="1000" disabled required
                                  placeholder="Explain why this report cannot be verified."></textarea>
                        <p class="small sub">Internal note, up to 1,000 characters. The reporter sees the status only.</p>
                    </div>
                    <button type="submit" id="rq-submit" hidden disabled>Save decision</button>
                </fieldset>
                <p id="rq-decision-status" role="alert" tabindex="-1"></p>
            </form>
            <p class="small" role="status" id="rq-connection"></p>
        </div>
    </dialog>
    <dialog id="rq-viewer" aria-labelledby="rq-caption">
        <div class="bar dlg-top">
            <h2 id="rq-caption">Evidence</h2>
            <button type="button" id="rq-close-file" class="plain" autofocus>Close</button>
        </div>
        <div id="rq-player"></div>
    </dialog>
</div>


<script>
(() => {
    const el = id => document.getElementById('rq-' + id);
    const base = {{ \Illuminate\Support\Js::from(route('officer.reviews.index')) }};
    const detail = el('detail'), viewer = el('viewer'), rows = el('rows');
    const district = el('district'), level = el('level');
    const time = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Colombo', hour: '2-digit', minute: '2-digit', second: '2-digit'
    });
    let page = 1, stopped = false, current = null, map = null, leaflet = null;
    let listRequest = null, detailRequest = null, timer = null, previous = '';

    // A decision is sent only after the officer submits the selected action.
    const form = el('decision'), submit = el('submit'), notice = el('decision-status');
    const radius = el('radius'), checked = el('checked'), reason = el('reason');
    let choice = '', saving = false, circle = null;

    // Pending is the shared queue. Finished decisions belong to the signed-in officer.
    const search = el('search'), tabs = [...el('views').querySelectorAll('button')];
    let tab = 'Pending', searchTimer = null;
    const headings = {
        Pending: 'Pending reports', Verified: 'Verified by me', Rejected: 'Rejected by me'
    };

    function switchView(next, specific = '') {
        if (saving || stopped || detail.open) return;
        tab = next;
        for (const button of tabs) button.setAttribute('aria-pressed', String(button.dataset.tab === tab));
        if (specific) {
            district.value = level.value = '';
            search.value = specific;
        }
        el('sort').textContent = tab === 'Pending' ? 'Newest first' : 'Latest decision first';
        el('level-label').textContent = tab === 'Verified' ? 'Confirmed severity' : 'Severity';
        change(1);
    }

    for (const button of tabs) button.onclick = () => switchView(button.dataset.tab);
    search.oninput = () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => { if (!stopped && !detail.open) change(1); }, 300);
    };
    search.onkeydown = event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            change(1);
        }
    };

    function displayDecision(report) {
        const saved = report.review;
        const panel = el('readback');
        form.hidden = Boolean(saved);
        el('controls').disabled = Boolean(saved);
        panel.hidden = !saved;
        panel.replaceChildren();
        el('heading').textContent = saved ? 'Decision details' : 'Report details';
        if (!saved) return;

        const verified = saved.decision === 'Verified';
        panel.classList.toggle('rejected', !verified);
        const top = node('div', '', 'bar');
        top.append(node('h3', saved.decision + ' by you'), node('span', saved.decided, 'small'));
        const summary = verified
            ? 'Confirmed severity: ' + saved.confirmed_severity + ' · Affected radius: ' +
                saved.radius_m.toLocaleString('en-GB') + ' m'
            : 'Rejection reason: ' + saved.reason;
        panel.append(top, node('p', summary, 'multiline'));
        if (!verified) panel.append(node('p', 'This internal note is hidden from the reporter.', 'small sub'));
    }

    function drawZone(report, metres) {
        circle?.remove();
        circle = L.circle([Number(report.latitude), Number(report.longitude)], {
            radius: metres, color: '#225b86', weight: 2, fillOpacity: .12, interactive: false
        }).addTo(map).bringToBack();
        map.fitBounds(circle.getBounds(), {padding: [20,20], maxZoom: 19});
    }


    function clearZone() {
        checked.checked = false;
        circle?.remove();
        circle = null;
    }

    function choose(next) {
        if (saving) return;
        choice = next;
        const verify = next === 'Verified';
        const reject = next === 'Rejected';
        clearZone();
        el('verify').setAttribute('aria-pressed', String(verify));
        el('reject').setAttribute('aria-pressed', String(reject));
        el('zone').hidden = !verify;
        el('rejection').hidden = !reject;
        el('severity').disabled = radius.disabled = checked.disabled = !verify;
        reason.disabled = !reject;
        submit.disabled = submit.hidden = !next;
        submit.classList.toggle('reject', reject);
        submit.textContent = verify ? 'Confirm verification' : 'Confirm rejection';
        notice.textContent = '';
    }

    function resetDecision() {
        form.reset();
        suggestion = null;
        edited = false;
        describeArea();
        choose('');
        el('location-summary').textContent = '';
    }

    el('verify').onclick = () => { choose('Verified'); el('severity').focus(); };
    el('reject').onclick = () => { choose('Rejected'); reason.focus(); };
    // The browser previews a rule. Only the server selects offices and commits the decision.
    const zoneRules = {{ \Illuminate\Support\Js::from(config('affected_areas', [])) }};
    const severity = el('severity'), useRule = el('use');
    let suggestion = null, edited = false;

    function describeArea() {
        const manual = Boolean(severity.value) && suggestion === null;
        el('assist').classList.toggle('manual', manual);
        el('proposal').textContent = !severity.value
            ? 'Choose a confirmed severity to see a suggestion.'
            : manual
                ? 'No matching rule. Review the location and enter a radius manually.'
                : 'Suggested radius · ' + suggestion.toLocaleString('en-GB') + ' m' +
                    (edited && radius.valueAsNumber !== suggestion ? ' · Manual value kept' : '');
        useRule.hidden = suggestion === null || radius.valueAsNumber === suggestion;
    }

    function applySuggestion() {
        clearZone();
        edited = false;
        radius.value = suggestion === null ? '' : String(suggestion);
        describeArea();
    }

    severity.onchange = () => {
        clearZone();
        const value = zoneRules?.[current?.category]?.[severity.value];
        suggestion = Number.isInteger(value) && value >= 1 && value <= 100000 ? value : null;
        if (!edited || !radius.value) applySuggestion();
        else describeArea();
    };
    radius.oninput = () => {
        clearZone();
        edited = radius.value !== '';
        describeArea();
    };
    useRule.onclick = () => {
        applySuggestion();
        radius.focus();
    };
    el('area').onclick = async () => {
        const report = current;
        if (!report || !radius.reportValidity()) return;
        if (!map) await el('load-map').onclick();
        if (current !== report || choice !== 'Verified' || saving) return;
        if (!map || !radius.checkValidity()) {
            notice.textContent = 'Check the radius and map connection before previewing the area.';
            return;
        }
        notice.textContent = '';
        drawZone(report, radius.valueAsNumber);
        el('map').scrollIntoView({block: 'center'});
    };

    function busy(value) {
        saving = value;
        el('controls').disabled = el('close').disabled = value;
        form.setAttribute('aria-busy', String(value));
        el('files').querySelectorAll('button').forEach(btn => btn.disabled = value);
    }

    detail.addEventListener('cancel', event => { if (saving) event.preventDefault(); });

    form.onsubmit = async event => {
        event.preventDefault();
        const report = current;
        if (!report || report.review || tab !== 'Pending' || stopped || saving || !choice || !form.reportValidity()) return;
        const payload = { decision: choice };
        if (choice === 'Verified') {
            payload.confirmed_severity = el('severity').value;
            payload.radius_m = radius.valueAsNumber;
            payload.location_checked = checked.checked;
        } else {
            payload.reason = reason.value.trim();
            if (!payload.reason) {
                notice.textContent = 'Enter a rejection reason.';
                reason.focus();
                return;
            }
        }

        const endpoint = base + '/' + encodeURIComponent(report.reference) + '/decision';
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        listRequest?.abort();
        listRequest = null;
        busy(true);
        notice.textContent = 'Saving decision…';
        let leave = '', saved = false;
        try {
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {
                    'Accept': 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.elements.namedItem('_token').value
                },
                body: JSON.stringify(payload), signal: request.signal,
            });
            if (response.redirected || [401,403,419].includes(response.status)) {
                busy(false);
                lock();
                return;
            }
            if ([404,409].includes(response.status)) {
                leave = 'This report is no longer available for review. The queue has been updated.';
            } else if (response.status === 422) {
                const result = await response.json();
                notice.textContent = Object.values(result.errors || {}).flat()[0] || 'Check the decision details.';
            } else if (response.status === 429) {
                notice.textContent = 'Too many requests. Wait a minute and check the queue again.';
            } else {
                if (response.status !== 201) throw new Error('No confirmation');
                const result = await response.json();
                if (result.reference !== report.reference || result.status !== choice) throw new Error('Unexpected result');
                saved = true;
                const count = response.headers.get('X-DMEAS-Referral-Count');
                let message = '';
                if (result.status === 'Verified') {
                    message = count === '0' ? ' Needs review. Check Authority routing.'
                        : count ? ' Automatic referrals recorded · ' + count + '.'
                        : ' Check Authority routing.';
                }
                leave = report.reference + ' · ' + result.status + '.' + message
                    + (result.status === 'Verified' ? ' Local alerts processed for eligible civilians.' : ' No alert issued.');
            }
        } catch {
            notice.textContent = 'Save not confirmed. Check your connection and the queue before trying again.';
        } finally {
            clearTimeout(timeout);
            if (!stopped) {
                busy(false);
                if (leave) {
                    detail.close();
                    forgetReport();
                    el('message').classList.toggle('saved', saved);
                    el('message').textContent = leave;
                    if (saved) {
                        const link = node('button', 'View in ' + payload.decision);
                        link.type = 'button';
                        link.onclick = () => switchView(payload.decision, report.reference);
                        el('message').append(' ', link);
                    }
                    rows.replaceChildren();
                    previous = '';
                    el('count').textContent = 'Updating reports…';
                    el('paging').hidden = true;
                } else notice.focus();
                refresh(true);
            }
        }
    };

    function node(tag, content, cls) {
        const n = document.createElement(tag);
        n.textContent = content;
        if (cls) n.className = cls;
        return n;
    }

    function clearPlayer() {
        const video = el('player').querySelector('video');
        if (video) {
            video.pause();
            video.removeAttribute('src');
            video.load();
        }
        el('player').replaceChildren();
    }

    function forgetReport() {
        current = null;
        el('readback').replaceChildren();
        el('readback').hidden = true;
        resetDecision();
        if (viewer.open) viewer.close();
        clearPlayer();
        map?.remove();
        map = null;
        el('map').hidden = true;
        el('map').replaceChildren();
        for (const id of ['title','ref','facts','description','point','files','connection']) {
            el(id).replaceChildren();
        }
    }

    el('close-file').onclick = () => viewer.close();
    viewer.addEventListener('close', () => { if (!stopped && !viewer.open) clearPlayer(); });
    el('close').onclick = () => detail.close();
    detail.addEventListener('close', () => { if (!stopped && !detail.open) forgetReport(); });

    function lock() {
        stopped = true;
        clearInterval(timer);
        listRequest?.abort();
        detailRequest?.abort();
        if (detail.open) detail.close();
        forgetReport();
        const back = node('a', 'Return to dashboard');
        back.href = {{ \Illuminate\Support\Js::from(route('dashboard')) }};
        document.getElementById('rq').replaceChildren(
            node('h1', 'Review access has ended'), back
        );
    }

    async function json(url, controller) {
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            const res = await fetch(url, {
                credentials: 'same-origin', cache: 'no-store',
                headers: { Accept: 'application/json' }, signal: controller.signal
            });
            if (res.redirected || [401, 403, 419].includes(res.status)) {
                lock();
                throw new Error('Access ended');
            }
            if (res.status === 404) return null;
            if (!res.ok) throw new Error('Could not load data');
            return await res.json();
        } finally { clearTimeout(timeout); }
    }

    function showFile(file, label) {
        clearPlayer();
        const media = document.createElement(file.video ? 'video' : 'img');
        if (file.video) {
            media.controls = true;
            media.playsInline = true;
            media.preload = 'metadata';
            media.setAttribute('aria-label', label);
        } else media.alt = label;
        media.onerror = () => {
            if (el('player').firstChild === media) {
                el('player').textContent = 'This file cannot be displayed. Check your connection and review access.';
                refresh();
            }
        };
        media.src = file.url;
        el('caption').textContent = label;
        el('player').append(media);
        viewer.showModal();
    }

    // Fetch the map library and tiles only on request. Coordinates remain available offline.
    function loadAsset(tag, path, hash) {
        return new Promise((resolve, reject) => {
            const asset = document.createElement(tag);
            const url = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.' + path;
            asset.integrity = hash;
            asset.crossOrigin = 'anonymous';
            if (tag === 'link') { asset.rel = 'stylesheet'; asset.href = url; }
            else asset.src = url;
            asset.onload = resolve;
            asset.onerror = () => { asset.remove(); reject(new Error('Map unavailable')); };
            document.head.append(asset);
        });
    }

    el('load-map').onclick = async () => {
        const report = current;
        if (!report || map) return;
        el('load-map').disabled = true;
        el('map-status').textContent = 'Loading map…';
        try {
            leaflet ??= Promise.all([
                loadAsset('link','css','sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY='),
                loadAsset('script','js','sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=')
            ]);
            await leaflet;
            if (current !== report || !detail.open) return;
            el('map').hidden = false;
            const point = [Number(report.latitude), Number(report.longitude)];
            map = L.map(el('map'), { scrollWheelZoom: false }).setView(point, 15);
            const tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                noWrap: true, maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
            });
            el('map-status').textContent = 'The red marker shows the reported location.';
            tiles.on('tileerror', () => {
                if (current === report) el('map-status').textContent = 'Some map images could not load. Check the coordinates.';
            });
            tiles.addTo(map);
            L.circleMarker(point, { radius: 9, color: 'white', fillColor: '#ae342c', fillOpacity: 1, weight: 3 }).addTo(map);
            if (report.review?.decision === 'Verified') {
                drawZone(report, report.review.radius_m);
                el('map-status').textContent = 'The blue circle shows the saved affected area.';
            }
            el('load-map').hidden = true;
        } catch {
            leaflet = null;
            if (current !== report) return;
            map?.remove();
            map = null;
            el('map').hidden = true;
            el('map-status').textContent = 'Map unavailable. Check the coordinates or try again.';
            el('load-map').disabled = false;
        }
    };

    function display(report) {
        current = report;
        resetDecision();
        displayDecision(report);
        el('location-summary').textContent = report.district + ' · ' + report.latitude + ', ' + report.longitude;
        el('title').textContent = report.title;
        el('ref').textContent = report.reference;
        el('facts').replaceChildren();
        for (const [label, value] of [
            ['Disaster type',report.category], ['Estimated severity',report.severity],
            ['District',report.district], ['Nearby landmark',report.landmark],
            ['Time of incident',report.occurred], ['Reported',report.reported]
        ]) {
            const cell = document.createElement('div');
            cell.append(node('dt', label), node('dd', value ?? 'Not provided'));
            el('facts').append(cell);
        }
        el('description').textContent = report.description;
        el('point').textContent = report.latitude + ', ' + report.longitude;
        el('load-map').hidden = false;
        el('load-map').textContent = report.review?.decision === 'Verified' ? 'Show affected area' : 'Show map';
        el('load-map').disabled = false;
        el('map-status').textContent = 'Opening the map requests tiles from OpenStreetMap for this area.';
        el('files').replaceChildren();
        el('evidence').textContent = 'Supporting evidence (' + report.media.length + ')';
        if (!report.media.length) el('files').textContent = 'No files attached.';
        report.media.forEach((file, i) => {
            const label = (file.video ? 'Video ' : 'Photo ') + (i+1) + ' · ' + file.format;
            const btn = node('button', label, 'plain');
            btn.type = 'button';
            btn.onclick = () => showFile(file, label);
            el('files').append(btn);
        });
        detail.showModal();
        detail.scrollTop = 0;
        refresh(true);
    }

    async function openReport(item) {
        clearTimeout(searchTimer);
        detailRequest?.abort();
        const request = detailRequest = new AbortController();
        el('message').classList.remove('saved');
        el('message').textContent = 'Loading report…';
        try {
            const data = await json(item.url, request);
            if (detailRequest !== request || stopped) return;
            if (!data || (tab === 'Pending' ? Boolean(data.review) : data.review?.decision !== tab)) {
                el('message').textContent = 'This report is no longer available in this list.';
                refresh(true);
                return;
            }
            el('message').textContent = '';
            display(data);
        } catch {
            if (!stopped && detailRequest === request) el('message').textContent = 'Unable to open the report. Please try again.';
        } finally {
            if (detailRequest === request) detailRequest = null;
        }
    }

    function render(data) {
        page = data.page;
        for (const button of tabs) {
            const value = data.counts?.[button.dataset.tab];
            button.querySelector('span').textContent = value ?? '–';
        }
        const key = JSON.stringify([tab, page, data.total, data.reports]);
        if (key === previous) return;
        previous = key;
        const focus = rows.contains(document.activeElement) ? document.activeElement.dataset.ref : null;
        const frag = document.createDocumentFragment();
        if (!data.reports.length) {
            const empty = tab === 'Pending' ? 'No reports are waiting for your review.'
                : 'You have not ' + tab.toLowerCase() + ' any reports yet.';
            frag.append(node('p', district.value || level.value || search.value.trim()
                ? 'No reports match these filters.' : empty, 'empty'));
        }
        for (const item of data.reports) {
            const row = node('article', '', 'item');
            const main = document.createElement('div');
            const meta = node('p', '', 'meta');
            meta.append(node('span', item.category + ' · ' + item.district));
            if (tab === 'Pending') meta.append(node('span', item.reported));
            else {
                meta.append(node('span', tab + ' · ' + item.decided, 'state ' + tab.toLowerCase()));
                if (item.radius_m) meta.append(node('span', item.radius_m.toLocaleString('en-GB') + ' m radius'));
            }
            main.append(meta, node('h3', item.title), node('p', item.reference, 'ref'));
            const severity = node('span', item.severity, 'level');
            severity.dataset.level = item.severity;
            const label = tab === 'Pending' ? 'View report' : 'View decision';
            const button = node('button', label, 'plain');
            button.type = 'button';
            button.dataset.ref = item.reference;
            button.setAttribute('aria-label', label + ' · ' + item.title);
            button.onclick = () => openReport(item);
            row.append(main, severity, node('span', item.files + (item.files === 1 ? ' file' : ' files'), 'small'), button);
            frag.append(row);
        }
        rows.replaceChildren(frag);
        if (focus) [...rows.querySelectorAll('button')].find(b => b.dataset.ref === focus)?.focus({preventScroll:true});
        el('count').textContent = headings[tab] + ' (' + data.total + ')';
        el('paging').hidden = data.pages <= 1;
        el('page').textContent = 'Page ' + page + ' of ' + data.pages;
        el('prev').disabled = page <= 1;
        el('next').disabled = page >= data.pages;
    }

    async function refresh(restart = false) {
        if (stopped || saving || document.hidden || (listRequest && !restart)) return;
        listRequest?.abort();
        const request = listRequest = new AbortController();
        const url = new URL(base);
        const watching = current;
        url.searchParams.set('page', page);
        url.searchParams.set('tab', tab);
        if (search.value.trim()) url.searchParams.set('q', search.value.trim());
        if (watching?.review) url.searchParams.set('revision', watching.review.revision);
        if (district.value) url.searchParams.set('district', district.value);
        if (level.value) url.searchParams.set('severity', level.value);
        if (watching) url.searchParams.set('watch', watching.reference);
        try {
            const data = await json(url, request);
            if (listRequest !== request || stopped || saving) return;
            if (!data || !Array.isArray(data.reports) || (data.tab && data.tab !== tab)) {
                throw new Error('Missing queue');
            }
            if (watching && current === watching && (watching.review ? data.accessible : data.pending) !== true) {
                if (viewer.open) viewer.close();
                detail.close();
                forgetReport();
                el('message').textContent = 'The open report is no longer available in this list.';
            }
            render(data);
            el('sync').removeAttribute('data-warn');
            el('sync').textContent = 'Checked ' + time.format(new Date()) + ' · Every 5 seconds';
            el('connection').textContent = '';
        } catch {
            if (stopped || document.hidden || listRequest !== request) return;
            el('sync').dataset.warn = '';
            el('sync').textContent = 'Updates paused. Retrying automatically.';
            el('connection').textContent = 'Showing the last known details. Retrying automatically.';
        } finally {
            if (listRequest === request) listRequest = null;
        }
    }

    function change(nextPage) {
        clearTimeout(searchTimer);
        detailRequest?.abort();
        detailRequest = null;
        page = nextPage;
        previous = '';
        rows.replaceChildren();
        el('message').classList.remove('saved');
        el('message').textContent = '';
        el('paging').hidden = true;
        el('count').textContent = 'Loading reports…';
        refresh(true);
    }

    district.onchange = level.onchange = () => change(1);
    el('reset').onclick = () => { search.value = district.value = level.value = ''; change(1); };
    el('prev').onclick = () => change(page-1);
    el('next').onclick = () => change(page+1);
    function resume() {
        clearInterval(timer);
        if (document.hidden || stopped) { listRequest?.abort(); return; }
        refresh(true);
        timer = setInterval(() => refresh(), 5000);
    }
    document.addEventListener('visibilitychange', resume);
    window.addEventListener('dmeas:review', () => refresh());
    window.addEventListener('online', resume);
    window.addEventListener('pageshow', event => { if (event.persisted) resume(); });
    resume();
})();
</script>
@endsection
