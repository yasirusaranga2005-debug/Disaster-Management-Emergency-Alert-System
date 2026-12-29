@if($dmUser->active && $dmUser->hasVerifiedEmail() && in_array($dmCode, ['admin','officer'], true))
    <link rel="stylesheet" href="{{ asset('dmeas-analytics.css') }}">
    <a id="an-link" href="{{ route('routing.analytics') }}" @if(request()->routeIs('routing.analytics')) aria-current="page" @endif>
        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M3 3v18h18M8 16v-5m5 5V5m5 11V8"/></svg>
        <span class="dm-full">Analytics</span><span class="dm-short">Stats</span>
    </a>
@endif
