@php
    $localTime = fn ($time) => \Carbon\CarbonImmutable::parse($time, 'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i');
@endphp
<nav aria-label="Filter alerts" class="la-tabs">
    @foreach(['all' => 'All', 'unread' => 'Unread', 'closed' => 'Closed'] as $key => $text)
        <a href="{{ route('alerts.index', ['box' => $key]) }}" @if($key === $box) aria-current="page" @endif>
            {{ $text }} <b>{{ $counts[$key] }}</b>
        </a>
    @endforeach
</nav>
@forelse($rows as $row)
    @php
        $unread = $row->read_sequence < $row->sequence_no;
        $closed = $row->status === 'Closed';
    @endphp
    <article class="la-card {{ $closed ? 'is-closed' : '' }} {{ $unread ? 'is-new' : '' }}">
        <div class="la-row">
            <div class="la-row">
                @if($unread)<b class="la-unread">Unread</b>@endif
                <b class="la-pill la-{{ strtolower($row->confirmed_severity) }}">{{ $row->confirmed_severity }} severity</b>
            </div>
            <small>{{ $localTime($row->recorded_at) }}</small>
        </div>
        <h2>{{ $row->category }} in {{ $row->district }}</h2>
        <div class="la-ref">{{ $row->reference }}</div>
        <div class="la-state">
            <strong>{{ $row->status }}</strong>
            <span>Confirmed radius · {{ number_format($row->radius_m) }} m</span>
        </div>
        <p>{{ $closed ? 'This incident has been closed. Its earlier updates are available below.' : 'Your selected point was within the confirmed area at verification. Check official local guidance for updates.' }}</p>
        @unless($closed)
            <div class="la-row" style="justify-content:flex-start;gap:10px 22px;flex-wrap:wrap">
                <a href="{{ route('routing.map', ['focus' => $row->reference]) }}">View affected area →</a>
                <a style="font-weight:600" href="{{ route('routing.resources', ['focus' => $row->reference]) }}">Find nearby resources →</a>
            </div>
            <div class="la-row" style="justify-content:flex-start;gap:8px 12px;margin-top:8px;flex-wrap:wrap">
                @foreach(['hospital'=>'Hospitals','shelter'=>'Shelters'] as $near=>$label)
                    <a href="{{ route('routing.resources',['focus'=>$row->reference,'near'=>$near]) }}"
                       style="display:inline-flex;align-items:center;min-height:40px;padding:6px 14px;border:1px solid #acc5d3;border-radius:7px;background:#f6fafc;color:#185575;font-weight:600;text-decoration:none">{{ $label }} →</a>
                @endforeach
            </div>
        @endunless
        <div class="la-row la-tail">
            <details data-track="history-{{ $row->verification_id }}">
                <summary>Status history</summary>
                <ol>
                    @foreach($row->events as $event)
                        <li>{{ $event->status }}<small>{{ $localTime($event->recorded_at) }}</small></li>
                    @endforeach
                </ol>
            </details>
            @if($unread)
                <form action="{{ route('alerts.read', $row->verification_id) }}" method="post" data-mark>
                    @csrf
                    <input type="hidden" name="sequence" value="{{ $row->sequence_no }}">
                    <input type="hidden" name="box" value="{{ $box }}">
                    <input type="hidden" name="page" value="{{ $page }}">
                    <button type="submit" class="la-light" id="la-read-{{ $row->verification_id }}">Mark as read</button>
                </form>
            @else
                <span class="la-seen">✓ Read</span>
            @endif
        </div>
    </article>
@empty
    <div class="la-card la-empty">
        <svg aria-hidden="true" width="46" height="46" viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round">
            <path d="M36 19a12 12 0 0 0-24 0c0 12-4 12-4 16h32c0-4-4-4-4-16M20 41h8M4 17q0-7 6-12m34 12q0-7-6-12"/>
        </svg>
        @if($box === 'all')
            <h2>No alerts yet</h2>
            <p>New incidents will appear here if an officer verifies an area that includes your saved point.</p>
        @elseif($box === 'unread')
            <h2>You’re up to date</h2>
            <p>New alerts and changes to earlier incidents appear here.</p>
        @else
            <h2>No closed incidents</h2>
            <p>Closed incidents you received will appear here.</p>
        @endif
    </div>
@endforelse
@if($pages > 1)
    <nav class="la-row la-pager" aria-label="Alert pages">
        @if($page > 1)<a href="{{ route('alerts.index', ['box' => $box, 'page' => $page - 1]) }}">Previous</a>@endif
        <span>Page {{ $page }} of {{ $pages }}</span>
        @if($page < $pages)<a href="{{ route('alerts.index', ['box' => $box, 'page' => $page + 1]) }}">Next</a>@endif
    </nav>
@endif
