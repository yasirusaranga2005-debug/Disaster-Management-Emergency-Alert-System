@extends('routing.panel')
@section('title', 'Authority inbox')
@section('intro', 'Review referrals for your linked offices. Confirming receipt does not assign a team or change the incident status. Times are local to Sri Lanka.')
@section('workspace')
<link rel="stylesheet" href="{{ asset('dmeas-inbox.css') }}">
<div class="ai">
    {{-- Keep the search input outside the refreshed part of the page. --}}
    <form class="ai-search" method="get" role="search" action="{{ route('routing.inbox') }}">
        <input type="hidden" name="box" value="{{ $box }}">
        <label for="ai-query">Find a referral
            <input type="search" id="ai-query" name="q" value="{{ $q }}" maxlength="150"
                   placeholder="Title, reference or office">
        </label>
        <button type="submit">Search</button>
        @if($q !== '')
            <a class="action" href="{{ route('routing.inbox', ['box' => $box]) }}">Clear search</a>
        @endif
    </form>
    <div id="ar-list">
        @fragment('list')
        <div id="ar-content">
            @php
                $local = static fn ($stamp) => \Carbon\CarbonImmutable::parse($stamp, 'UTC')
                    ->setTimezone('Asia/Colombo')->format('d M Y, H:i');
                $tabs = ['pending' => 'Awaiting receipt', 'received' => 'Acknowledged', 'history' => 'History'];
            @endphp
            <nav class="ai-tabs" aria-label="Receipt status">
                @foreach($tabs as $key => $text)
                    <a id="ai-tab-{{ $key }}" href="{{ route('routing.inbox', ['box' => $key, 'q' => $q]) }}"
                       @if($key === $box) aria-current="page" @endif>
                        @if($key === 'pending')
                            <b class="ai-long">Awaiting receipt</b><b class="ai-brief">Awaiting</b>
                        @else
                            {{ $text }}
                        @endif
                        <span>{{ $counts[$key] }}</span>
                    </a>
                @endforeach
            </nav>
            <div class="row ai-top">
                <h2>{{ $tabs[$box] }} ({{ $pager->total() }})</h2>
                <span class="hint">{{ $box === 'history' ? 'Under control or closed' :
                    ($box === 'received' ? 'Most recently acknowledged first' : 'Newest referrals first') }}</span>
            </div>
            @forelse($pager as $row)
                <article class="ai-card {{ $box }}" aria-labelledby="ai-heading-{{ $row->id }}">
                    <div>
                        <div class="ai-meta">
                            <span class="chip {{ strtolower($row->severity) }}">{{ $row->severity }} severity</span>
                            <span>{{ $row->category }} · {{ $row->district }}</span>
                            <span class="hint">{{ $row->status }}</span>
                        </div>
                        <h3 id="ai-heading-{{ $row->id }}">{{ $row->title }}</h3>
                        <span class="ref">{{ $row->reference }}</span>
                        <p class="ai-office">
                            <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"
                                 fill="none" stroke="currentColor" stroke-width="1.7">
                                <path d="M3 9L12 3L21 9Z M5 10V19 M10 10V19 M14 10V19 M19 10V19 M2 21H22"/>
                            </svg>
                            <strong>{{ $row->office }}</strong>
                        </p>
                        <p class="hint">{{ $row->auto_id ? 'Automatic referral' : 'Manual referral' }}
                            · {{ number_format($row->radius_m) }} m radius</p>
                    </div>
                    <div class="ai-state">
                        <span class="hint">Referred {{ $local($row->routed_at) }}</span>
                        @if($row->acknowledged_at)
                            <span class="ai-heading saved">✓ Acknowledged</span>
                            <span class="hint">{{ $row->receiver }} · {{ $local($row->acknowledged_at) }}</span>
                        @elseif($box === 'pending')
                            <span class="ai-heading">Awaiting receipt</span>
                            <details id="ai-confirm-{{ $row->id }}">
                                <summary id="ai-action-{{ $row->id }}" aria-describedby="ai-heading-{{ $row->id }}">
                                    <span class="ai-open">Acknowledge receipt</span>
                                    <span class="ai-cancel">Cancel</span>
                                </summary>
                                <form method="post" action="{{ route('routing.receipt', ['referral' => $row->id]) }}">
                                    @csrf
                                    <input type="hidden" name="q" value="{{ $q }}">
                                    <p class="hint">Confirm receipt for <strong>{{ $row->office }}</strong>?
                                        Your name and the time will be recorded.</p>
                                    <button type="submit" id="ai-save-{{ $row->id }}">Confirm receipt</button>
                                </form>
                            </details>
                        @else
                            <span class="ai-heading">No receipt recorded</span>
                        @endif
                    </div>
                </article>
            @empty
                <div class="ai-empty">
                    <h3>{{ $q !== '' ? 'No matching referrals' : 'No referrals in this view' }}</h3>
                    <p class="hint">{{ $q !== '' ? 'Try another search or switch tabs.' :
                        'Only referrals for your active office links appear here.' }}</p>
                </div>
            @endforelse
            @if($pager->hasPages())
                <div class="row ai-bottom">
                    <span class="hint">Page {{ $pager->currentPage() }} of {{ $pager->lastPage() }}</span>
                    <div class="row">
                        @if($pager->previousPageUrl())
                            <a class="action" id="ai-prev" href="{{ $pager->previousPageUrl() }}">Previous</a>
                        @endif
                        @if($pager->nextPageUrl())
                            <a class="action" id="ai-next" href="{{ $pager->nextPageUrl() }}">Next</a>
                        @endif
                    </div>
                </div>
            @endif
        </div>
        @endfragment
    </div>
</div>
@endsection