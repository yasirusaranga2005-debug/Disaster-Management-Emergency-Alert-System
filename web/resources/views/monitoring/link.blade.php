@if($dmStaff)
    <a id="mon-link" href="{{ route('routing.monitor') }}" @if(request()->routeIs('routing.monitor')) aria-current="page" @endif>
        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <rect x="2" y="3" width="20" height="15" rx="2"/><path d="M5 11h3l2-5 3 9 2-5 1 1h3M9 21h6m-3-3v3"/>
        </svg>
        <span class="dm-full">System monitoring</span><span class="dm-short">Monitor</span>
    </a>
@endif
