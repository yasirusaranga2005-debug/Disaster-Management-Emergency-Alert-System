@if($dmCode === 'officer' && $dmUser->can('reviewAny', \App\Models\Incident::class))
    <a id="ih-link" href="{{ route('routing.history.index') }}" @if(request()->routeIs('routing.history.*')) aria-current="page" @endif>
        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true">
            <path d="M3 11a9 9 0 1 1 2 7M3 5v6h6M12 7v5l3 2"/>
        </svg>
        <span class="dm-full">Incident history</span><span class="dm-short">History</span>
    </a>
@endif
