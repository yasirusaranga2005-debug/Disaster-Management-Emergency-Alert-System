@extends('auth.layout')
@php
    // The dashboard route already checks the account role and email verification.
    $panel = request()->query('panel');
    $directory = $panel === 'staff';
    $inviting = $panel === 'invite';
    $home = route('dashboard', ['role' => 'admin']);
    $staffUrl = route('dashboard', ['role' => 'admin', 'panel' => 'staff']);
    $inviteUrl = route('dashboard', ['role' => 'admin', 'panel' => 'invite']);
    $heading = $directory ? 'Staff accounts' : ($inviting ? 'Invite staff' : 'Administrator Dashboard');
    $initials = fn ($name) => collect(preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY))
        ->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->join('');
    $oldText = fn ($key) => is_string(old($key)) ? old($key) : '';
@endphp
@section('title', $heading)
@section('content')

<style>
    .ad { overflow-wrap:anywhere; color:var(--ink); --pad:clamp(18px,2.1vw,28px) }
    .ad :is(h1,h2,p,button,form,fieldset) { margin:0 }
    .ad h2 { font-size:19px; line-height:1.35 }
    .ad small,.ad .sub { color:var(--sub); font-size:14px; line-height:1.55 }
    .ad .line,.ad .person,.ad .actions { display:flex; align-items:center; flex-wrap:wrap; gap:12px }
    .ad .line { justify-content:space-between }
    .ad .block { margin-top:20px }
    .ad .pad { padding:var(--pad) }
    .ad .box { border:1px solid var(--line); border-radius:8px; background:white; min-width:0 }
    .ad .hero { background:white url("{{ asset('dmeas-coast.svg') }}") no-repeat right center;
        background-size:auto 100%; padding:30px 42% 30px var(--pad) }
    .ad .hero p,.ad .heading p,.ad .info p { margin-top:6px }
    .ad .hero .actions { margin-top:22px }
    .ad button,.ad a.btn { width:auto; margin:0; padding:10px 16px; font-size:15px; line-height:1.35;
        min-height:43px; display:inline-flex; align-items:center; justify-content:center; gap:8px;
        font-weight:600; cursor:pointer; border:1px solid transparent; border-radius:5px; text-decoration:none }
    .ad a.btn { background:var(--blue); color:#fff }
    .ad a.btn:hover { background:#153e61 }
    .ad .actions .light,.ad a.light { background:white; color:var(--blue); border-color:#a4b6c5 }
    .ad .actions .light:hover,.ad a.light:hover { background:#f2f7fc }
    .ad .actions .stop { border-color:#d7b4b1; color:#922f24; background:white; margin-left:auto }
    .ad .actions .stop:hover { background:#fff1ee }
    .ad .notice { background:#e8f4ed; border-left:4px solid #367454; padding:13px 16px; margin:0 0 18px; color:#215238 }
    .ad .notice[role=alert] { background:#fff1ee; border-color:#b93c32; color:#862d25 }
    .ad .rowTitle { padding:18px var(--pad) }
    .ad .person { min-width:0; flex-wrap:nowrap; gap:13px }
    .ad .avatar { width:42px; height:42px; border-radius:50%; display:grid; place-items:center; flex:none;
        background:#e6eff7; color:#214f74; font-size:14px; font-weight:650 }
    .ad .avatar.responder { color:#2d6250; background:#e5f1ed }
    .ad .name,.ad .person small { display:block; min-width:0 }
    .ad .record { display:grid; align-items:center; gap:15px;
        grid-template-columns:minmax(0,1.5fr) minmax(150px,1fr) minmax(85px,.45fr) 96px;
        padding:17px var(--pad); font-size:15px }
    .ad .list > * { border-top:1px solid #dfe6ed }
    .ad .list details { margin:0 }
    .ad details[data-account] { scroll-margin-top:calc(var(--top) + 15px) }
    .ad .titles { color:var(--sub); background:#f7f9fb; font-size:14px; font-weight:600; padding-block:11px }
    .ad .titles span:last-child { text-align:right }
    .ad .status { font-size:13px; justify-self:start; font-weight:600; padding:4px 10px; border-radius:4px;
        color:#505e69; background:#edf1f4 }
    .ad .status.active { background:#e7f4ec; color:#245e42 }
    .ad .status.invited { color:#7c4b0a; background:#fff2d5 }
    .ad .end { justify-self:end; color:var(--blue); font-weight:600; display:inline-flex; align-items:center; gap:6px }
    .ad summary { list-style:none; cursor:pointer }
    .ad summary::-webkit-details-marker { display:none }
    .ad summary:hover,.ad details[open] summary { background:#f7fafc }
    .ad details[open] .end svg { transform:rotate(180deg) }
    .ad .tools { padding:6px var(--pad) 20px; background:#f7fafc }
    .ad .tools select { width:auto; min-width:0 }
    .ad select { width:100%; min-height:44px; padding:9px 11px }
    .ad .filters { display:grid; grid-template-columns:minmax(140px,1.8fr) minmax(220px,1fr) minmax(135px,.7fr) auto;
        gap:14px; align-items:end; padding:18px var(--pad) }
    .ad .filters label,.ad .invite label { margin:0 0 5px; font-size:14px; font-weight:600; display:block }
    .ad .invite label { margin-top:19px }
    .ad .filters input,.ad .invite input { height:44px }
    .ad .filters button { padding-inline:5px; background:none; color:var(--blue); text-decoration:underline; text-underline-offset:3px }
    .ad .inviteGrid { display:grid; grid-template-columns:minmax(0,1.15fr) minmax(0,1fr); gap:22px; align-items:start }
    .ad .invite .actions { margin-top:24px }
    .ad .recipient { padding:19px 0; border-bottom:1px solid var(--line) }
    .ad .preview .roleChoice { font-size:15px; line-height:1.5; font-weight:600; padding:14px 0 }
    .ad .preview .sub { max-width:54ch }
    .ad .info { border-top:1px solid var(--line); padding-top:17px; font-size:15px; margin-top:18px }
    .ad .preview svg { color:var(--blue) }
    .ad [hidden] { display:none !important }
    @media(max-width:1220px) {
        .ad .hero { background-size:40% auto }
        .ad .filters { grid-template-columns:minmax(0,1fr) auto }
        .ad .filters > div:first-child { grid-column:1/-1 }
        .ad .filters > div:nth-child(3) { min-width:150px }
        .ad .filters button { grid-column:1/-1; justify-self:start; padding:0; min-height:32px }
    }
    @media(max-width:1050px) {
        .ad .titles { display:none }
        .ad .record:not(.titles) { grid-template-columns:minmax(0,1fr) auto; gap:6px 12px }
        .ad .record .job { grid-column:1; grid-row:2; padding-left:55px; color:var(--sub); font-size:14px }
        .ad .record .status { grid-row:1; grid-column:2; justify-self:end }
        .ad .record .end { grid-column:2; grid-row:2 }
        .ad .inviteGrid { grid-template-columns:minmax(0,1fr); gap:16px }
        .ad .hero { background-size:35% auto; padding-right:35% }
    }
    @media(max-width:620px) {
        .ad .hero { background-image:none; padding:var(--pad) }
        .ad .heading .btn { margin-top:3px }
        .ad .filters { grid-template-columns:minmax(0,1fr); gap:10px }
        .ad .person { gap:10px }
        .ad .avatar { width:35px; height:35px; font-size:13px }
        .ad .record .job { padding-left:45px }
        .ad .actions .stop { margin-left:0 }
        .ad .tools select { width:100% }
        .ad .actions { gap:9px }
        .ad button,.ad a.btn { padding-inline:12px }
        .ad .hero .actions { margin-top:16px }
    }
    @media(max-width:450px) {
        .ad .record .person { grid-column:1/-1 }
        .ad .record .job { grid-column:1/-1; padding-left:0; margin-block:4px }
        .ad .record .status { grid-row:3; grid-column:1; justify-self:start }
        .ad .record .end { grid-row:3; grid-column:2; min-height:38px }
        .ad .record { padding-block:13px }
        .ad .tools button { flex:1 0 auto }
    }
</style>

<div class="ad">
    @if(session('notice'))
        <p class="notice" role="status">{{ session('notice') }}</p>
    @endif
    @if($errors->any())
        <p class="notice" role="alert">{{ $errors->first() }}</p>
    @endif

    @if($inviting)
        <div class="heading">
            <h1>Invite staff</h1>
            <p>Send a personal setup link to a government officer or emergency responder.</p>
        </div>
        <div class="inviteGrid block">
            <form class="invite box pad" id="invite-form" method="POST" action="{{ route('staff.store') }}">
                @csrf
                <h2>Staff details</h2>
                <label for="name">Full name</label>
                <input id="name" name="name" maxlength="120" value="{{ $oldText('name') }}" required>
                <label for="email">Email address</label>
                <input id="email" name="email" type="email" maxlength="254" value="{{ $oldText('email') }}" required>
                <label for="role">Role</label>
                <select id="role" name="role" required>
                    <option value="">Select a role</option>
                    <option value="officer" @selected($oldText('role') === 'officer')>Government Officer</option>
                    <option value="responder" @selected($oldText('role') === 'responder')>Emergency Responder</option>
                </select>
                <div class="actions">
                    <button type="submit">Send invitation</button>
                    <a class="btn light" href="{{ $staffUrl }}">Cancel</a>
                </div>
            </form>
            <aside class="preview box pad" aria-label="Invitation summary">
                <div id="recipient-preview" hidden>
                    <div class="line">
                        <h2>Invitation preview</h2>
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                            <rect x="2" y="5" width="20" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>
                        </svg>
                    </div>
                    <div class="person recipient">
                        <span class="avatar" id="recipient-avatar" aria-hidden="true"></span>
                        <div class="name"><strong id="recipient-name"></strong><small id="recipient-email"></small></div>
                    </div>
                    <div class="roleChoice" id="recipient-role"></div>
                    <p class="sub">Check the recipient and role before sending. The email link lets this person set their own password.</p>
                </div>
                <div class="info">
                    <strong>After you send</strong>
                    <p>The account appears as <b>Invited</b>. It changes to <b>Active</b> after setup. You can resend the link from <a href="{{ $staffUrl }}">Staff accounts</a>.</p>
                </div>
            </aside>
        </div>
    @else
        @if($directory)
            <div class="heading line">
                <div>
                    <h1>Staff accounts</h1>
                    <p>Manage staff roles, account access and invitations.</p>
                </div>
                <a class="btn" href="{{ $inviteUrl }}">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 12h16M12 4v16"/></svg>
                    Invite staff
                </a>
            </div>
        @else
            <div class="box hero">
                <h1>Administrator Dashboard</h1>
                <p>{{ $user->name }} · Email verified</p>
                <div class="actions">
                    <a class="btn" href="{{ $inviteUrl }}">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 12h16M12 4v16"/></svg>
                        Invite staff
                    </a>
                    <a class="btn light" href="{{ route('routing.authorities') }}">Manage authorities</a>
                </div>
            </div>
        @endif

        <div class="box block">
            @if($directory)
                <form id="staff-filter" class="filters" role="search" hidden>
                    <div>
                        <label for="staff-query">{{ $staff->hasPages() ? 'Search this page' : 'Search staff' }}</label>
                        <input id="staff-query" type="search" placeholder="Name or email address" autocomplete="off">
                    </div>
                    <div>
                        <label for="staff-role">Role</label>
                        <select id="staff-role">
                            <option value="">All roles</option>
                            <option value="officer">Government Officer</option>
                            <option value="responder">Emergency Responder</option>
                        </select>
                    </div>
                    <div>
                        <label for="staff-status">Status</label>
                        <select id="staff-status">
                            <option value="">All statuses</option>
                            <option>Active</option>
                            <option>Invited</option>
                            <option>Inactive</option>
                        </select>
                    </div>
                    <button type="reset">Clear filters</button>
                </form>
                @if($staff->hasPages())
                    <p class="sub rowTitle">Filters apply to this page. Use Previous or Next to check other accounts.</p>
                @endif
            @else
                <div class="line rowTitle">
                    <h2>Recently added staff</h2>
                    <a href="{{ $staffUrl }}">View all staff</a>
                </div>
            @endif

            <div class="list">
                @if($staff->count())
                    <div class="record titles" aria-hidden="true">
                        <span>Staff member</span><span>Role</span><span>Status</span><span>Action</span>
                    </div>
                @endif
                @foreach(($directory ? $staff->getCollection() : $staff->getCollection()->take(5)) as $s)
                    @php
                        $status = !$s->active ? 'Inactive' : ($s->hasVerifiedEmail() ? 'Active' : 'Invited');
                        $openMember = request()->query('member') === (string) $s->id;
                    @endphp
                    @if($directory)
                        <details id="member-{{ $s->id }}" data-account="{{ $s->role->code }}" @if($openMember) open @endif>
                        <summary class="record">
                    @else
                        <div class="record">
                    @endif
                        <span class="person">
                            <span class="avatar {{ $s->role->code }}" aria-hidden="true">{{ $initials($s->name) }}</span>
                            <span class="name"><strong>{{ $s->name }}</strong><small>{{ $s->email }}</small></span>
                        </span>
                        <span class="job">{{ $s->role->name }}</span>
                        <b class="status {{ strtolower($status) }}" @if($status === 'Invited') data-staff-id="{{ $s->id }}" aria-live="polite" @endif>{{ $status }}</b>
                        @if($directory)
                            <span class="end">Manage
                                <svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M4 7l6 6 6-6"/></svg>
                            </span>
                        </summary>
                        <form class="actions tools" method="POST" action="{{ route('staff.update', $s->id) }}">
                            @csrf
                            @method('PATCH')
                            @if($s->active)
                                <select name="role" aria-label="Role for {{ $s->name }}">
                                    <option value="officer" @selected($s->role->code === 'officer')>Government Officer</option>
                                    <option value="responder" @selected($s->role->code === 'responder')>Emergency Responder</option>
                                </select>
                                <button name="action" value="role">Save role</button>
                                <button class="light" name="action" value="resend">Resend link</button>
                                <button class="stop" name="action" value="disable"
                                    onclick="return confirm('Disable this account and revoke its password?')">Deactivate</button>
                            @else
                                <button name="action" value="enable">Reactivate and send link</button>
                            @endif
                        </form>
                        </details>
                        @else
                            <a class="end" aria-label="Manage {{ $s->name }}"
                               href="{{ route('dashboard', ['role'=>'admin','panel'=>'staff','member'=>$s->id,'page'=>$staff->currentPage()]) }}#member-{{ $s->id }}">Manage</a>
                        </div>
                        @endif
                @endforeach
                @if(!$staff->count())
                    <p class="pad">{{ $staff->currentPage() > 1 ? 'No staff on this page.' : 'No staff accounts yet.' }}
                        <a href="{{ $staff->currentPage() > 1 ? $staffUrl : $inviteUrl }}">{{ $staff->currentPage() > 1 ? 'Back to staff' : 'Invite your first staff member' }}</a>
                    </p>
                @elseif($directory)
                    <p class="pad" id="staff-empty" hidden>No matching staff on this page. Try another name or clear the filters.</p>
                @endif
            </div>
            @if($directory)
                @php
                    $staff->appends(['panel' => 'staff']);
                @endphp
                <div class="line rowTitle">
                    <small id="staff-results" aria-live="polite">{{ $staff->count() }} on this page</small>
                    @if($staff->hasPages())
                        <div class="actions">
                            @if($staff->previousPageUrl()) <a class="btn light" href="{{ $staff->previousPageUrl() }}">Previous</a> @endif
                            <span class="sub">Page {{ $staff->currentPage() }}</span>
                            @if($staff->nextPageUrl()) <a class="btn light" href="{{ $staff->nextPageUrl() }}">Next</a> @endif
                        </div>
                    @endif
                </div>
            @endif
        </div>
    @endif
</div>

<script>
(() => {
    const byId = id => document.getElementById(id);
    const invite = byId('invite-form');
    if (invite) {
        // Render typed data only as text. No preview request is sent.
        const preview = () => {
            const name = byId('name').value.trim();
            const role = byId('role');
            byId('recipient-name').textContent = name || 'Staff member';
            byId('recipient-email').textContent = byId('email').value.trim() || 'Email address';
            byId('recipient-role').textContent = role.value ? role.selectedOptions[0].text : 'No role selected';
            const avatar = byId('recipient-avatar');
            avatar.textContent = name ? name.split(/\s+/).slice(0,2).map(w => Array.from(w)[0]).join('').toUpperCase() : '–';
            avatar.classList.toggle('responder', role.value === 'responder');
        };
        invite.addEventListener('input', preview);
        invite.addEventListener('change', preview);
        window.addEventListener('pageshow', preview);
        byId('recipient-preview').hidden = false;
        preview();
        return;
    }

    const filters = byId('staff-filter');
    const staff = Array.from(document.querySelectorAll('.ad details[data-account]'));
    function applyFilters() {
        if (!filters) return;
        const q = byId('staff-query').value.trim().toLowerCase();
        const role = byId('staff-role').value;
        const status = byId('staff-status').value;
        let count = 0;
        for (const row of staff) {
            const person = row.querySelector('.name');
            const text = Array.from(person.children, el => el.textContent).join(' ').toLowerCase();
            row.hidden = !text.includes(q) || (role && row.dataset.account !== role)
                || (status && row.querySelector('.status').textContent.trim() !== status);
            if (!row.hidden) count++;
        }
        if (byId('staff-empty')) byId('staff-empty').hidden = count !== 0;
        byId('staff-results').textContent = 'Showing ' + count + ' of ' + staff.length + ' on this page';
    }
    if (filters) {
        filters.hidden = false;
        filters.addEventListener('input', applyFilters);
        filters.addEventListener('change', applyFilters);
        filters.addEventListener('reset', () => requestAnimationFrame(applyFilters));
        filters.addEventListener('submit', event => { event.preventDefault(); applyFilters(); });
        window.addEventListener('pageshow', applyFilters);
        applyFilters();
    }

    // The existing JSON endpoint accepts up to eight staff IDs.
    let busy = false, timer;
    async function check() {
        clearTimeout(timer);
        if (document.hidden || busy) return;
        const waiting = document.querySelectorAll('.ad .invited[data-staff-id]');
        if (!waiting.length) return;
        const url = new URL(location.pathname, location.origin);
        waiting.forEach(badge => url.searchParams.append('ids[]', badge.dataset.staffId));
        busy = true;
        let retry = true;
        try {
            const response = await fetch(url, {
                headers:{Accept:'application/json'}, cache:'no-store', signal:AbortSignal.timeout(10000)
            });
            if (response.redirected || [401,403,422].includes(response.status)) {
                retry = false;
            } else if (response.ok) {
                const {active} = await response.json();
                let changed = false;
                waiting.forEach(badge => {
                    if (!active.includes(badge.dataset.staffId)) return;
                    badge.classList.replace('invited','active');
                    badge.textContent = 'Active';
                    changed = true;
                });
                if (changed) applyFilters();
            }
        } catch {
            // A short network interruption should not close an open Manage panel.
        } finally {
            busy = false;
            if (retry && !document.hidden && document.querySelector('.ad .invited[data-staff-id]')) {
                timer = setTimeout(check, 2000);
            }
        }
    }
    window.addEventListener('dmeas:staff', () => check());
    document.addEventListener('visibilitychange', check);
    window.addEventListener('pageshow', event => { if (event.persisted) check(); });
    check();
})();
</script>
@endsection
