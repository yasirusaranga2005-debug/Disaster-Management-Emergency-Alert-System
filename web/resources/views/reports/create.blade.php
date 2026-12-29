@extends('auth.layout')
@section('title', 'Report a disaster')

@section('content')
<style>
    main > section { width: min(840px, 94%); }
    .notice { padding: 11px 14px; margin: 16px 0 20px; background: #fff7e4; color: #523b0a; border-left: 4px solid #d29826; }
    .fields { display: grid; grid-template-columns: 1fr 1fr; gap: 16px 22px; }
    .fields > div { min-width: 0; }
    .wide { grid-column: 1 / -1; }
    .fields label { margin: 0 0 5px; }
    .fields span { color: #505b65; font-weight: 400; }
    select, textarea { width: 100%; padding: 10px 12px; border: 1px solid #89939c; border-radius: 4px; font: inherit; background: white; color: inherit; }
    select, .fields input { min-width: 0; height: 46px; }
    textarea { resize: vertical; display: block; }
    .actions { display: flex; align-items: center; justify-content: space-between; gap: 18px; border-top: 1px solid #d8dcdf; margin-top: 24px; padding-top: 18px; }
    .actions button { width: auto; padding-inline: 24px; margin: 0; }
    dialog { width: min(520px, 92%); padding: 24px; color: inherit; border: 0; border-radius: 6px; }
    dialog::backdrop { background: rgb(15 28 42 / 55%); }
    dialog[open] { display: flex; flex-direction: column; max-height: 91vh; max-height: 91dvh; }
    dialog h2 { margin: 0; }
    dialog p { margin-bottom: 10px; }
    dialog dl { overflow-y: auto; margin: 0; min-height: 0; padding-right: 6px; }
    dialog .actions { margin-top: 15px; gap: 10px; padding-top: 14px; }
    dialog .actions button { padding-inline: 12px; }
    @media (min-width: 525px) {
        dialog dl { display: grid; grid-template-columns: 142px minmax(0,1fr); gap: 12px; padding-block: 8px; }
        dialog dl dt, dialog dl dd { margin: 0; }
    }
    @media (max-height: 410px) {
        dialog[open] { display: block; }
        dialog dl { overflow-y: visible; }
    }
    dt { font-weight: 600; margin-top: 12px; }
    dd { margin: 2px 0; white-space: pre-wrap; overflow-wrap: anywhere; color: #394956; }
    .actions .secondary { background: white; color: #214d76; border: 1px solid #9dabb7; }
    .actions .secondary:hover { background: #edf3f8; }
    .actions button:disabled { opacity: .68; cursor: wait; }
    .saved { padding: 16px 18px; border-left: 4px solid #27634c; background: #eef7f1; margin: 20px 0; }
    .saved p { margin: 0 0 5px; }
    .saved strong { display: block; font: 600 clamp(12px, 3.8vw, 18px)/1.55 Consolas, monospace; overflow-wrap: anywhere; user-select: all; }
    #copy-ref { color: #214d76; background: transparent; text-decoration: underline; width: auto; margin-top: 4px; font-size: 15px; padding: 8px 0; }
    #copy-result { display: inline-block; margin-left: 10px; color: #23453a; font-size: 14px; }
    #receipt a.primary-link {
    padding: 11px 20px;
    background: #214d76;
    color: #ffffff !important;
    text-decoration: none;
    font-weight: 600;
    border-radius: 4px;
    text-align: center;
    transition: background 0.2s ease;
    }
    #receipt a.primary-link:hover {
    background: #173957;
    color: #ffffff !important;
    }
    #receipt { max-width: 560px; margin: auto; }
    #failure, #evidence-error { overflow-wrap: anywhere; }
    .evidence { margin: 22px 0; padding: 18px 0 0; border-top: 1px solid #d8dcdf; }
    .evidence h2 { font-size: 20px; margin: 0; }
    .evidence h2 span { font-size: 15px; color: #505b65; font-weight: 400; }
    .evidence p { margin: 6px 0 12px; }
    .evidence-bar { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 14px; }
    .evidence-bar button { margin: 0; background: white; color: #214d76; border: 1px solid #8295a6;
        display: flex; align-items: center; gap: 8px; font-size: 15px; width: auto; min-height: 44px; }
    .evidence-bar button:hover { background: #edf3f8; }
    .evidence-bar button:disabled { opacity: .6; cursor: default; }
    #evidence-summary { color: #505b65; font-size: 14px; }
    #evidence-list { list-style: none; margin: 0; padding: 0; }
    #evidence-list li { display: grid; grid-template-columns: 104px 1fr auto; align-items: center;
        gap: 12px; padding: 12px 0; border-bottom: 1px solid #e2e6e9; }
    .evidence img, .evidence video { width: 104px; height: 74px; background: #f0f3f5;
        object-fit: contain; border: 1px solid #d8dcdf; border-radius: 4px; }
    .file-text { min-width: 0; font-size: 15px; overflow-wrap: anywhere; }
    .file-text small { display: block; margin-top: 3px; font-size: 14px; color: #505b65; }
    #evidence-list button { padding: 8px; margin: 0; width: auto; min-height: 44px;
        background: white; color: #8d2928; font-size: 14px; text-decoration: underline; }
    #evidence-list button:hover { background: #fff3f1; }
    #evidence-note { font-size: 14px; margin-top: 12px; }
    @media (max-width: 510px) {
        #evidence-list li { grid-template-columns: 86px minmax(0,1fr); gap: 0 12px; }
        .evidence img, .evidence video { width: 86px; grid-row: 1 / span 2; }
        #evidence-list button { grid-column: 2; padding: 6px 0; justify-self: start; }
    }
    @media (max-width: 600px) {
        main > section { width: 100%; }
        .fields { grid-template-columns: 100%; }
        .actions { flex-direction: column-reverse; }
        .actions button, .primary-link { width: 100%; }
    }
</style>

<div id="entry">
<h1>Report a disaster</h1>
<p class="notice">An officer will review your report. Submitting it does not dispatch emergency services or send a public alert.</p>

@if ($districts->isEmpty() || $categories->isEmpty())
    <p role="alert">The district or disaster type list is unavailable. Please try again later.</p>
    <a href="{{ route('dashboard') }}">Back to dashboard</a>
@else
    <form id="incident-report" method="POST" enctype="multipart/form-data" action="{{ route('reports.store') }}">
    @csrf
    <input type="hidden" name="submission_token" value="{{ $submissionToken }}">
    <div class="fields" id="details">
        <div class="wide">
            <label for="title">Report title</label>
            <input id="title" name="title" maxlength="150" required placeholder="For example, flooding near the bus station">
        </div>
        <div>
            <label for="category_id">Disaster type</label>
            <select id="category_id" name="category_id" required>
                <option value="">Select a type</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}">{{ $category->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="severity">Estimated severity</label>
            <select id="severity" name="severity" required>
                <option value="">Select severity</option>
                @foreach ($severities as $level)
                    <option value="{{ $level }}">{{ $level }}</option>
                @endforeach
            </select>
        </div>
        <div class="wide">
            <label for="description">What happened?</label>
            <textarea id="description" name="description" maxlength="10000" rows="3" required placeholder="Describe what you saw and who was affected."></textarea>
        </div>
        <div>
            <label for="district_id">District</label>
            <select id="district_id" name="district_id" required>
                <option value="">Select a district</option>
                @foreach ($districts as $district)
                    <option value="{{ $district->id }}">{{ $district->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="landmark">Nearby landmark <span>(optional)</span></label>
            <input id="landmark" name="landmark" maxlength="255">
        </div>
        <div class="wide">
            <label for="occurred_at">When did it happen? <span>(optional, Sri Lanka time)</span></label>
            <input type="datetime-local" id="occurred_at" name="occurred_at">
        </div>
        @include('reports.location')
    </div>
    <div class="evidence" role="group" aria-labelledby="evidence-title">
        <h2 id="evidence-title">Supporting evidence <span>(optional)</span></h2>
        <p id="evidence-limits"></p>
        <div class="evidence-bar">
            <input type="file" id="evidence-picker" accept=".jpg,.jpeg,.png,.webp,.mp4" multiple hidden>
            <button type="button" id="add-evidence" aria-describedby="evidence-limits" disabled>
                <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 16V3M7 8l5-5 5 5M4 14v6h16v-6"/>
                </svg>
                Add photos or video
            </button>
            <span id="evidence-summary" role="status"></span>
        </div>
        <p id="evidence-error" role="alert" hidden></p>
        <ul id="evidence-list"></ul>
        <p id="evidence-note">Only attach files relevant to the incident. Originals may contain location information.</p>
    </div>
    <p id="failure" role="alert" tabindex="-1" hidden></p>
    <div class="actions">
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
        <button type="submit" id="preview" disabled>Preview report</button>
    </div>
    <noscript><p>Enable JavaScript to preview and submit your report.</p></noscript>
    </form>

    <dialog id="review" aria-labelledby="review-title">
        <h2 id="review-title">Report preview</h2>
        <p>Check the details, especially the district and location, before submitting.</p>
        <dl tabindex="0" aria-label="Details to review"></dl>
        <div class="actions">
            <button type="button" id="edit" class="secondary">Back to editing</button>
            <button type="button" id="send">Submit report</button>
        </div>
    </dialog>
@endif
</div>

<div id="receipt" hidden>
    <h1 id="saved-title" tabindex="-1">Report submitted</h1>
    <div class="saved">
        <p>Report reference</p>
        <strong id="reference"></strong>
        <button type="button" id="copy-ref">Copy reference</button>
        <span id="copy-result" role="status"></span>
    </div>
    <p id="outcome">Your report was recorded as <strong>Reported</strong>. It is awaiting officer verification.</p>
    <p id="saved-media"></p>
    <p>Keep the reference to track your report. No public alert has been sent.</p>
    <div class="actions">
        <a href="{{ route('dashboard') }}">Back to dashboard</a>
        <a class="primary-link" href="{{ route('reports.create') }}">Report another incident</a>
    </div>
</div>

<script>
(() => {
    const byId = id => document.getElementById(id);
    const form = byId('incident-report');
    if (!form) return;

    const preview = byId('preview');
    const review = byId('review');
    const edit = byId('edit');
    const send = byId('send');
    const failure = byId('failure');
    const list = review.querySelector('dl');
    const fields = form.querySelectorAll('#details [name]');
    let busy = false;
    let snapshot;

    const limits = {{ \Illuminate\Support\Js::from($evidenceLimits) }};
    const files = [];
    const picker = byId('evidence-picker');
    const add = byId('add-evidence');
    const fileList = byId('evidence-list');
    const fileError = byId('evidence-error');
    const sizeText = bytes => bytes < 1048576
        ? Math.ceil(bytes / 1024) + ' KB'
        : Number((bytes / 1048576).toFixed(2)) + ' MB';
    const totalSize = () => files.reduce((sum, item) => sum + item.file.size, 0);

    byId('evidence-limits').textContent = limits.count
        ? 'JPG, PNG or WebP up to ' + sizeText(limits.photo) + ' each. MP4 up to ' +
            sizeText(limits.video) + ' each. Total limit ' + sizeText(limits.total) + '.'
        : 'Uploads are unavailable on this server. You can still submit a report without files.';

    function renderFiles() {
        fileList.replaceChildren();
        add.disabled = files.length >= limits.count;
        byId('evidence-summary').textContent = limits.count
            ? files.length + ' of ' + limits.count + ' files' + (files.length ? ' · ' + sizeText(totalSize()) : '')
            : '';

        files.forEach((item, index) => {
            const row = document.createElement('li');
            const media = document.createElement(item.video ? 'video' : 'img');
            if (item.video) {
                media.controls = true;
                media.preload = 'metadata';
                media.playsInline = true;
                media.setAttribute('aria-label', 'Preview of ' + item.file.name);
            } else {
                media.alt = 'Preview of ' + item.file.name;
            }
            media.src = item.url;

            const label = document.createElement('div');
            label.className = 'file-text';
            label.textContent = item.file.name;
            const size = document.createElement('small');
            size.textContent = (item.video ? 'Video' : 'Photo') + ' · ' + sizeText(item.file.size);
            label.append(size);
            media.addEventListener('error', () => {
                size.textContent = sizeText(item.file.size) + ' · Preview unavailable';
            });

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = 'Remove';
            remove.setAttribute('aria-label', 'Remove ' + item.file.name);
            remove.addEventListener('click', () => {
                files.splice(index, 1);
                URL.revokeObjectURL(item.url);
                fileError.hidden = true;
                failure.hidden = true;
                renderFiles();
                add.focus();
            });
            row.append(media, label, remove);
            fileList.append(row);
        });
    }

    add.addEventListener('click', () => picker.click());
    picker.addEventListener('change', () => {
        const rejected = [];
        for (const file of picker.files) {
            const video = /\.mp4$/i.test(file.name);
            let reason = '';
            if (files.length >= limits.count) reason = 'File limit reached.';
            else if (!video && !/\.(jpe?g|png|webp)$/i.test(file.name)) reason = 'Unsupported type.';
            else if (!file.size) reason = 'The file is empty.';
            else if (file.size > (video ? limits.video : limits.photo)) reason = 'File too large.';
            else if (file.size + totalSize() > limits.total) reason = 'Total size limit exceeded.';
            else if (files.some(item => item.file.name === file.name && item.file.size === file.size
                && item.file.lastModified === file.lastModified)) reason = 'Already selected.';
            if (reason) rejected.push(file.name + ' - ' + reason);
            else files.push({ file, video, url: URL.createObjectURL(file) });
        }
        picker.value = '';
        fileError.textContent = rejected.length ? 'Not added. ' + rejected.join(' ') : '';
        fileError.hidden = !rejected.length;
        failure.hidden = true;
        renderFiles();
    });
    renderFiles();

    byId('copy-ref').addEventListener('click', async () => {
        const ref = byId('reference');
        try {
            await navigator.clipboard.writeText(ref.textContent);
            byId('copy-result').textContent = 'Copied';
        } catch {
            window.getSelection()?.selectAllChildren(ref);
            byId('copy-result').textContent = 'Use the copy command on your device.';
        }
    });

    for (const field of fields) {
        field.addEventListener('input', () => field.setCustomValidity(''));
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (busy || review.open) return;
        failure.hidden = true;
        list.replaceChildren();

        for (const field of fields) {
            const value = field.value.trim();
            field.setCustomValidity(field.required && !value ? 'Enter a value.' : '');
            if (!field.reportValidity()) return;
            if (!value) continue;

            const label = document.createElement('dt');
            const detail = document.createElement('dd');
            label.textContent = field.labels[0].firstChild.textContent.trim();
            detail.textContent = field.tagName === 'SELECT'
                ? field.selectedOptions[0].text
                : field.type === 'datetime-local' ? value.replace('T', ' ') + ' (Sri Lanka)' : value;
            list.append(label, detail);
        }

        // Send the same values the reporter just reviewed.
        snapshot = new FormData(form);
        const evidenceTitle = document.createElement('dt');
        const evidenceNames = document.createElement('dd');
        evidenceTitle.textContent = 'Evidence';
        evidenceNames.textContent = files.length
            ? files.map(({file}) => file.name + ' (' + sizeText(file.size) + ')').join('\n')
            : 'No files attached';
        list.append(evidenceTitle, evidenceNames);
        if (files.length) {
            snapshot.append('evidence_count', String(files.length));
            for (const item of files) snapshot.append('evidence[]', item.file);
        }
        review.showModal();
        review.scrollTop = 0;
        list.scrollTop = 0;
    });
    preview.disabled = false;

    edit.addEventListener('click', () => review.close());
    review.addEventListener('cancel', event => {
        if (busy) event.preventDefault();
    });

    function showError(text) {
        review.close();
        failure.textContent = text;
        failure.hidden = false;
        failure.focus();
    }

    send.addEventListener('click', async () => {
        if (busy || !review.open || !snapshot) return;
        busy = edit.disabled = send.disabled = true;
        send.textContent = 'Submitting…';
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), files.length ? 120000 : 30000);
        const unknown = 'We could not confirm submission. Retry this form without reloading to avoid a duplicate.';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: snapshot,
                signal: controller.signal
            });
            const data = await response.json().catch(() => null);

            if (response.status === 413) {
                showError('The server rejected the upload size. Remove a file or choose a smaller one.');
                return;
            }
            if (response.status === 422) {
                const errors = Object.values(data?.errors || {}).flat();
                showError(errors.join(' ') || 'Check the report details and try again.');
                return;
            }
            if (response.status === 401 || response.status === 419 || response.redirected) {
                showError('Your session has expired. Sign in again and reopen the form.');
                return;
            }
            if (response.status === 403) {
                showError('This account cannot submit reports.');
                return;
            }
            if (response.status === 429) {
                showError('Too many attempts. Wait one minute and retry this form.');
                return;
            }
            if (!response.ok || !data?.reference) {
                showError(unknown);
                return;
            }

            byId('reference').textContent = data.reference;
            const count = Number(data.evidence_count);
            byId('saved-media').textContent = count > 0
                ? 'Evidence saved with this report (' + count + ' ' + (count === 1 ? 'file' : 'files') + ').'
                : 'No files were attached to this report.';
            if (data.duplicate) {
                byId('saved-title').textContent = 'Report already received';
                byId('outcome').textContent = 'This form was submitted earlier. The original report was kept without changes.';
            }
            review.close();
            byId('entry').hidden = true;
            byId('receipt').hidden = false;
            byId('saved-title').focus();
            window.scrollTo(0, 0);
            snapshot = null;
            files.forEach(item => URL.revokeObjectURL(item.url));
            files.length = 0;
            fileList.replaceChildren();
        } catch {
            showError(unknown);
        } finally {
            clearTimeout(timer);
            busy = edit.disabled = send.disabled = false;
            send.textContent = 'Submit report';
        }
    });
})();
</script>
@endsection
